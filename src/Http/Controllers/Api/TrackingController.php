<?php

namespace KeyAgency\KaiPersonalize\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use KeyAgency\KaiPersonalize\Models\Event;
use KeyAgency\KaiPersonalize\Models\PageView;
use KeyAgency\KaiPersonalize\Models\Visitor;
use KeyAgency\KaiPersonalize\Models\VisitorAttribute;
use KeyAgency\KaiPersonalize\Models\VisitorSession;
use KeyAgency\KaiPersonalize\Services\FingerprintService;

class TrackingController
{
    /**
     * Receive client-side behavioral events
     */
    public function track(Request $request): JsonResponse
    {
        // Check if behavioral tracking is enabled
        if (! config('kai-personalize.features.behavioral_tracking')) {
            return response()->json(['status' => 'disabled'], 200);
        }

        // Validate referer to prevent cross-origin attacks
        if (! $this->isValidReferer($request)) {
            Log::warning('Kai tracking: Invalid referer', [
                'ip' => $request->ip(),
                'referer' => $request->headers->get('referer'),
                'origin' => $request->headers->get('origin'),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Invalid origin',
            ], 403);
        }

        // Maximum events per request to prevent abuse
        $maxEvents = config('kai-personalize.performance.max_events_per_request', 50);

        $validator = Validator::make($request->all(), [
            'visitor_id' => 'required|string|max:255',
            'session_id' => 'required|string|max:255',
            'events' => "required|array|min:1|max:{$maxEvents}",
            'events.*.type' => 'required|string|max:50|regex:/^[a-z0-9_]+$/i',
            'events.*.data' => 'required|array',
            'fingerprint' => 'nullable|string|max:255',
            'visitor_key' => ['nullable', 'string', 'regex:/^v2_[0-9a-f]{32}$/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Sanitize event types to prevent injection
        $events = collect($request->input('events', []))->map(function ($event) {
            $event['type'] = preg_replace('/[^a-z0-9_]/i', '', $event['type']);
            // Remove any potentially dangerous keys from event data
            $event['data'] = $this->sanitizeEventData($event['data']);

            return $event;
        })->all();

        $visitorId = $request->input('visitor_id');
        $sessionId = $request->input('session_id');

        // Find visitor by fingerprint_hash (visitor_id from client is the fingerprint)
        $visitor = Visitor::where('fingerprint_hash', $visitorId)->first();

        if (! $visitor) {
            // Create a new visitor if not found
            $visitor = Visitor::resolve($visitorId, $sessionId);
        }

        // Find or create session
        $session = VisitorSession::where('session_id', $sessionId)->first();

        if (! $session) {
            // Get request data for session
            $ipAddress = config('kai-personalize.features.ip_tracking')
                ? $request->ip()
                : null;
            $userAgent = $request->userAgent();

            $session = VisitorSession::createOrUpdate(
                $visitor->id,
                $sessionId,
                $ipAddress,
                $userAgent
            );
        }

        $storedCount = 0;

        foreach ($events as $event) {
            try {
                Event::createEvent(
                    $visitor->id,
                    $session->id,
                    $event['type'],
                    $event['data']
                );
                $storedCount++;
            } catch (\Exception $e) {
                Log::warning('Failed to store Kai event', [
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Order matters. visitor_key is a random identifier the browser stores
        // and hands back; the fingerprint is derived from the device and
        // collides across people — on production 50 fingerprints covered 55% of
        // all sessions, one of them spanning 58 different user agents. Whenever
        // both arrive, the stored one wins.
        $newFingerprint = $request->input('visitor_key') ?: $request->input('fingerprint');

        if ($newFingerprint && $newFingerprint !== $visitorId) {

            // Check if this fingerprint already exists (visitor merge scenario)
            $existingVisitor = Visitor::where('fingerprint_hash', $newFingerprint)->first();

            if ($existingVisitor && $existingVisitor->id !== $visitor->id) {
                // Fingerprint already belongs to another visitor - use that visitor instead
                // This happens when the same user is tracked from different contexts
                $mergedFrom = $visitor;

                $this->mergeVisitor($mergedFrom, $existingVisitor, $session);

                // Use the existing visitor for response
                $visitor = $existingVisitor;

                Log::info('Kai tracking: Merged visitor to existing fingerprint', [
                    'temp_visitor_id' => $mergedFrom->id,
                    'existing_visitor_id' => $existingVisitor->id,
                    'fingerprint_hash' => $newFingerprint,
                ]);
            } else {
                // Fingerprint is unique - safe to update
                try {
                    $visitor->update([
                        'fingerprint_hash' => $newFingerprint,
                    ]);
                } catch (\Illuminate\Database\QueryException $e) {
                    // Race condition: another request just created this fingerprint
                    // Log and continue with current visitor
                    Log::warning('Kai tracking: Failed to update fingerprint_hash (race condition)', [
                        'visitor_id' => $visitor->id,
                        'fingerprint_hash' => $newFingerprint,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Point the session at whatever the visitor is called now. Without this
        // the middleware keeps looking up the old temp_ value on the next page
        // view, misses, and creates a fresh row for the endpoint to merge away
        // again. The route runs in the web group, so StartSession is active and
        // this is written back to the cookie — sendBeacon sends it along.
        Session::put(
            config('kai-personalize.session.visitor_id_key', 'kai_visitor_id'),
            $visitor->fingerprint_hash
        );

        return response()->json([
            'status' => 'success',
            'stored' => $storedCount,
            'visitor_id' => $visitor->id,
        ]);
    }

    /**
     * Move everything attached to a temporary visitor to the existing one.
     *
     * Parallel requests of one visitor touch the same rows, so MySQL can pick
     * this as the victim of a deadlock. The transaction runs it again, and a
     * merge is never left half done.
     *
     * Only query builder calls in here: a model believes it was saved after a
     * rollback, so the second attempt would skip its update.
     */
    protected function mergeVisitor(Visitor $from, Visitor $to, VisitorSession $session): void
    {
        DB::transaction(function () use ($from, $to, $session) {
            VisitorSession::whereKey($session->id)
                ->update(['visitor_id' => $to->id]);

            // Without page views and attributes, half the data stayed behind on a
            // record nobody looks up again, and a single visit counted as two
            // visitors in reporting.
            Event::where('session_id', $session->id)
                ->where('visitor_id', $from->id)
                ->update(['visitor_id' => $to->id]);

            PageView::where('visitor_id', $from->id)
                ->update(['visitor_id' => $to->id]);

            VisitorAttribute::where('visitor_id', $from->id)
                ->update(['visitor_id' => $to->id]);

            // Once emptied, the temporary visitor holds nothing. Leaving it in
            // place produces a blank record on every repeat visit, and the Control
            // Panel cannot tell one from a real visitor.
            //
            // Only a provisional record (temp_, or the bare sha256 that KaiTrack
            // used to generate) is removed: merging two real fingerprints must
            // never delete either of them.
            if (app(FingerprintService::class)->isProvisional((string) $from->fingerprint_hash)) {
                Visitor::whereKey($from->id)->delete();
            }
        }, 3);
    }

    /**
     * Get current visitor data for client-side tracking
     */
    public function visitor(Request $request): JsonResponse
    {
        $fingerprint = $request->query('fingerprint');
        $sessionId = $request->query('session_id');

        if (! $fingerprint || ! $sessionId) {
            return response()->json(['error' => 'Missing parameters'], 400);
        }

        $visitor = Visitor::where('fingerprint_hash', $fingerprint)->first();

        if (! $visitor) {
            return response()->json([
                'visitor_id' => null,
                'is_new' => true,
            ]);
        }

        $session = VisitorSession::where('session_id', $sessionId)->first();

        return response()->json([
            'visitor_id' => $visitor->id,
            'fingerprint_hash' => $visitor->fingerprint_hash,
            'session_id' => $session?->id,
            'visit_count' => $visitor->visit_count,
            'first_visit' => $visitor->first_visit_at?->toIso8601String(),
            'last_visit' => $visitor->last_visit_at?->toIso8601String(),
            'is_new' => false,
        ]);
    }

    /**
     * Sanitize event data to remove potentially dangerous values
     */
    protected function sanitizeEventData(array $data): array
    {
        $allowedKeys = [
            'max_depth', 'duration_ms', 'url', 'selector', 'element_id',
            'element_class', 'element_tag', 'click_x', 'click_y', 'page_height',
            'viewport_height', 'scroll_position', 'reading_time', 'visible',
            'form_id', 'form_name', 'field_name', 'field_type', 'video_id',
            'video_title', 'video_duration', 'video_position', 'video_percent',
            'custom', 'value', 'label', 'category', 'action',
        ];

        return collect($data)
            ->only($allowedKeys)
            ->map(function ($value) {
                // Sanitize string values
                if (is_string($value)) {
                    // Remove any HTML tags
                    $value = strip_tags($value);
                    // Limit length
                    $value = mb_substr($value, 0, 1000);
                }
                // Ensure numeric values are actually numeric
                elseif (is_numeric($value)) {
                    $value = is_float($value + 0) ? (float) $value : (int) $value;
                }
                // Ensure boolean values are actually boolean
                elseif (is_bool($value)) {
                    $value = (bool) $value;
                }

                return $value;
            })
            ->all();
    }

    /**
     * Validate the request comes from an allowed origin
     */
    protected function isValidReferer(Request $request): bool
    {
        $allowedOrigins = config('kai-personalize.tracking.allowed_origins');

        // If no allowed origins configured, allow all (for development)
        if (empty($allowedOrigins)) {
            return true;
        }

        $referer = $request->headers->get('referer');
        $origin = $request->headers->get('origin');

        // Check both referer and origin headers
        foreach ([$referer, $origin] as $header) {
            if (empty($header)) {
                continue;
            }

            foreach ($allowedOrigins as $allowed) {
                // Allow wildcard subdomains (e.g., *.example.com)
                if (str_starts_with($allowed, '*.')) {
                    $domain = substr($allowed, 2);
                    if (str_ends_with(parse_url($header, PHP_URL_HOST), $domain)) {
                        return true;
                    }
                }

                // Exact match or contains match
                if (str_contains($header, $allowed)) {
                    return true;
                }
            }
        }

        // Allow same-origin requests
        if ($referer && parse_url($referer, PHP_URL_HOST) === $request->getHost()) {
            return true;
        }

        return false;
    }
}
