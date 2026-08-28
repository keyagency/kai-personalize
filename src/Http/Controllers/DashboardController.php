<?php

namespace KeyAgency\KaiPersonalize\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use KeyAgency\KaiPersonalize\Models\ApiConnection;
use KeyAgency\KaiPersonalize\Models\Log;
use KeyAgency\KaiPersonalize\Models\PageView;
use KeyAgency\KaiPersonalize\Models\Rule;
use KeyAgency\KaiPersonalize\Models\Visitor;
use KeyAgency\KaiPersonalize\Models\VisitorSession;
use KeyAgency\KaiPersonalize\Support\EngagementScores;
use Statamic\Http\Controllers\CP\CpController;

class DashboardController extends CpController
{
    /** Accepted time windows. Anything else falls back to 'today'. */
    public const PERIODS = ['today', 'week', 'month', 'all'];

    public function index()
    {
        return view('kai-personalize::dashboard.index', [
            'title' => __('kai-personalize::messages.dashboard.title'),
        ]);
    }

    public function data(Request $request)
    {
        $period = $this->resolvePeriod($request->query('period'));
        $since = $this->periodStart($period);

        return response()->json([
            // Report back what the server actually used, so the UI labels the
            // numbers by that and not by what it thought it asked for.
            'period' => $period,
            'period_start' => $since?->toIso8601String(),
            'stats' => $this->getStatistics($since),
            'recentVisitors' => $this->getRecentVisitors(10, $since),
            'topPages' => $this->getTopPages(10, $since),
            'recentSessions' => $this->getRecentSessions(10, $since),
            'topEngagedVisitors' => $this->getTopEngagedVisitors(10, $since),
        ]);
    }

    /**
     * Strict whitelist. The value only selects a branch in periodStart(); it
     * never reaches the date arithmetic or the query itself.
     *
     * Deliberately not a validate(): a 422 on a dashboard fetch leaves the user
     * with an empty screen over a typo in the URL.
     */
    protected function resolvePeriod($period): string
    {
        return in_array($period, self::PERIODS, true) ? $period : 'today';
    }

    /**
     * Rolling windows, not calendar ones. A calendar week collapses to almost
     * nothing on a Monday morning — exactly when someone opens the dashboard to
     * look at the weekend.
     */
    protected function periodStart(string $period): ?Carbon
    {
        return match ($period) {
            'week' => Carbon::now()->subDays(7),
            'month' => Carbon::now()->subDays(30),
            'all' => null,
            default => Carbon::now()->startOfDay(),
        };
    }

    protected function getStatistics(?Carbon $since)
    {
        return [
            // Within the selected window
            'visitors_in_period' => Visitor::when($since, fn ($q) => $q->where('last_visit_at', '>=', $since))->count(),
            'new_in_period' => Visitor::when($since, fn ($q) => $q->where('first_visit_at', '>=', $since))->count(),
            'sessions_in_period' => VisitorSession::when($since, fn ($q) => $q->where('started_at', '>=', $since))->count(),
            'page_views_in_period' => PageView::when($since, fn ($q) => $q->where('viewed_at', '>=', $since))->count(),
            'rule_matches_in_period' => Log::when($since, fn ($q) => $q->where('created_at', '>=', $since))->count(),

            // All-time, shown as the second line under each card
            'total_visitors' => Visitor::count(),
            'total_sessions' => VisitorSession::count(),
            'total_rule_matches' => Log::count(),

            // A live gauge, deliberately outside the window: "active sessions in
            // the last 30 days" would be a meaningless number.
            'active_sessions' => VisitorSession::where('updated_at', '>=', Carbon::now()->subMinutes(30))
                ->whereNull('ended_at')
                ->count(),

            // Configuration, not a time series
            'total_rules' => Rule::count(),
            'active_rules' => Rule::where('is_active', true)->count(),
            'total_api_connections' => ApiConnection::count(),
            'active_api_connections' => ApiConnection::where('is_active', true)->count(),
        ];
    }

    protected function getRecentVisitors($limit = 10, ?Carbon $since = null)
    {
        return Visitor::when($since, fn ($q) => $q->where('last_visit_at', '>=', $since))
            ->orderBy('last_visit_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($visitor) {
                return [
                    'id' => $visitor->id,
                    'fingerprint' => substr($visitor->fingerprint_hash, 0, 8).'...',
                    'last_seen' => $visitor->last_visit_at?->diffForHumans(),
                    'first_seen' => $visitor->first_visit_at?->diffForHumans(),
                    'sessions_count' => $visitor->visit_count,
                    'is_returning' => $visitor->visit_count > 1,
                ];
            });
    }

    protected function getTopPages($limit = 10, ?Carbon $since = null)
    {
        return PageView::selectRaw('
            url_path,
            entry_title,
            entry_slug,
            collection_handle,
            COUNT(*) as views,
            COUNT(DISTINCT visitor_id) as unique_visitors,
            MIN(viewed_at) as first_view,
            MAX(viewed_at) as last_view
        ')
            ->when($since, fn ($q) => $q->where('viewed_at', '>=', $since))
            ->groupBy('url_path', 'entry_title', 'entry_slug', 'collection_handle')
            ->orderByDesc('views')
            ->limit($limit)
            ->get()
            ->map(function ($item) {
                return [
                    'name' => $item->entry_title ?: $item->url_path,
                    'url_path' => $item->url_path,
                    'entry_slug' => $item->entry_slug,
                    'views' => $item->views,
                    'unique_visitors' => $item->unique_visitors,
                ];
            });
    }

    protected function getRecentSessions($limit = 10, ?Carbon $since = null)
    {
        return VisitorSession::with('visitor')
            ->when($since, fn ($q) => $q->where('started_at', '>=', $since))
            ->orderBy('started_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($session) {
                $lastActivity = $session->ended_at ?? $session->updated_at;

                return [
                    'id' => $session->id,
                    'visitor_id' => $session->visitor_id,
                    'started' => $session->started_at?->diffForHumans(),
                    'last_activity' => $lastActivity?->diffForHumans(),
                    'pages_viewed' => $session->page_views,
                    'duration' => $session->started_at && $lastActivity
                        ? $session->started_at->diffInMinutes($lastActivity).' min'
                        : 'N/A',
                ];
            });
    }

    /**
     * Top engaged visitors, ordered by score.
     *
     * Was 1+3N queries (10.642 on production); is now 3 or 4 fixed, plus one
     * lookup for the display fields of the ten that remain.
     */
    protected function getTopEngagedVisitors($limit = 10, ?Carbon $since = null)
    {
        $top = EngagementScores::since($since)->top($limit);

        $visitors = Visitor::whereIn('id', $top->keys())->get()->keyBy('id');

        return $top->map(function (array $metrics, int $id) use ($visitors) {
            $visitor = $visitors[$id];

            return [
                'id' => $visitor->id,
                'fingerprint' => substr($visitor->fingerprint_hash, 0, 8).'...',
                'score' => $metrics['score'],
                'page_views' => $metrics['page_views'],
                'sessions' => $metrics['visits'],
                'last_seen' => $visitor->last_visit_at?->diffForHumans(),
            ];
        })->values();
    }
}
