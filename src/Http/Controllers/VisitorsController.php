<?php

namespace KeyAgency\KaiPersonalize\Http\Controllers;

use Illuminate\Http\Request;
use KeyAgency\KaiPersonalize\Models\Blacklist;
use KeyAgency\KaiPersonalize\Models\Visitor;
use Statamic\Http\Controllers\CP\CpController;

class VisitorsController extends CpController
{
    public function index(Request $request)
    {
        $query = Visitor::with(['sessions' => function ($query) {
            $query->latest()->limit(1);
        }]);

        // Filter by returning visitors
        if ($request->filled('returning')) {
            $query->where('visit_count', '>', 1);
        }

        // Filter by date range
        if ($request->filled('from')) {
            $query->where('first_visit_at', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->where('first_visit_at', '<=', $request->to);
        }

        // Search by fingerprint
        if ($request->filled('search')) {
            $query->where('fingerprint_hash', 'like', '%'.$request->search.'%');
        }

        $visitors = $query->orderBy('last_visit_at', 'desc')
            ->paginate(50);

        return view('kai-personalize::visitors.index', [
            'title' => __('kai-personalize::messages.visitors.title'),
            'visitors' => $visitors,
            'filters' => $request->all(),
        ]);
    }

    public function show($id)
    {
        // 'logs' is only counted, never read, so it stays out of the eager load.
        $visitor = Visitor::with(['sessions', 'attributes', 'pageViews', 'events'])
            ->findOrFail($id);

        // Built first so the engagement score can reuse it instead of running
        // its own three queries.
        $behaviorSummary = $visitor->behavioralSummary();

        $stats = [
            'engagement_score' => $visitor
                ->withEngagementMetrics(
                    $visitor->pageViews->count(),
                    $behaviorSummary['total_reading_time_ms'],
                    $behaviorSummary['max_scroll_depth'],
                    $visitor->sessions->count(),
                )
                ->engagementScore(),
            'total_sessions' => $visitor->sessions->count(),
            'total_page_views' => $visitor->pageViews->count(),
            'total_attributes' => $visitor->getRelation('attributes')->count(),
            'total_rule_matches' => $visitor->logs()->count(),
            'first_visit' => $visitor->first_visit_at,
            'last_visit' => $visitor->last_visit_at,
            'returning' => $visitor->visit_count > 1,
        ];

        $recentSessions = $visitor->sessions()
            ->latest('started_at')
            ->limit(10)
            ->get();

        $attributes = $visitor->attributes()
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->get();

        // Get pageview history
        $pageHistory = $visitor->pageViews()
            ->orderBy('viewed_at', 'desc')
            ->paginate(20);

        return view('kai-personalize::visitors.show', [
            'title' => 'Visitor: '.substr($visitor->fingerprint_hash, 0, 16).'...',
            'visitor' => $visitor,
            'stats' => $stats,
            'recentSessions' => $recentSessions,
            'attributes' => $attributes,
            'pageHistory' => $pageHistory,
            'behaviorSummary' => $behaviorSummary,
        ]);
    }

    public function blacklist(Request $request, $id)
    {
        $request->validate([
            'type' => 'required|in:bot_name,user_agent',
            'pattern' => 'required|string|max:255',
        ]);

        Blacklist::updateOrCreate(
            ['type' => $request->type, 'pattern' => strtolower($request->pattern)],
            ['description' => 'Added from visitor #'.$id, 'is_active' => true]
        );

        return back()->with('success', 'Pattern "'.e($request->pattern).'" added to blacklist.');
    }

    public function destroy($id)
    {
        $visitor = Visitor::findOrFail($id);
        $visitor->delete(); // Cascade delete will handle sessions, attributes, logs

        return redirect()
            ->route('statamic.cp.kai-personalize.visitors.index')
            ->with('success', __('kai-personalize::messages.visitors.deleted'));
    }
}
