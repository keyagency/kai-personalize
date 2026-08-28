<?php

namespace KeyAgency\KaiPersonalize\Http\Controllers;

use Carbon\Carbon;
use KeyAgency\KaiPersonalize\Edition;
use KeyAgency\KaiPersonalize\Models\Event;
use KeyAgency\KaiPersonalize\Models\PageView;
use KeyAgency\KaiPersonalize\Support\JsonAggregate;
use Illuminate\Http\Request;
use Statamic\Http\Controllers\CP\CpController;

class PageAnalyticsController extends CpController
{
    public function __construct()
    {
        // Block access to analytics in lite edition
        if (Edition::isLite()) {
            abort(403, __('kai-personalize::messages.analytics.pro_feature'));
        }
    }

    public function index()
    {
        return view('kai-personalize::analytics.pages', [
            'title' => __('kai-personalize::messages.analytics.pages.title'),
        ]);
    }

    public function data(Request $request)
    {
        $pages = $this->getPageAnalytics();

        return response()->json([
            'pages' => $pages->items(),
            'pagination' => [
                'current_page' => $pages->currentPage(),
                'total' => $pages->total(),
                'per_page' => $pages->perPage(),
                'links' => $pages->toArray()['links'] ?? [],
            ],
        ]);
    }

    public function showBySlug($slug)
    {
        // Find the page URL by entry_slug
        $pageView = PageView::where('entry_slug', $slug)->first();

        if (!$pageView) {
            // Fall back to query parameter for non-entry pages
            return $this->show();
        }

        $urlPath = $pageView->url_path;

        return $this->renderPageDetail($urlPath);
    }

    public function show()
    {
        // Get URL path from query parameter
        $urlPath = request()->query('path', '/');

        // Ensure path has leading slash
        $urlPath = '/' . ltrim($urlPath, '/');

        return $this->renderPageDetail($urlPath);
    }

    protected function renderPageDetail($urlPath)
    {
        // Get page statistics with defaults
        try {
            $stats = array_merge([
                'total_views' => 0,
                'unique_visitors' => 0,
                'avg_scroll_depth' => 0,
                'avg_reading_time_ms' => 0,
            ], $this->getPageStats($urlPath) ?? []);
        } catch (\Exception $e) {
            $stats = [
                'total_views' => 0,
                'unique_visitors' => 0,
                'avg_scroll_depth' => 0,
                'avg_reading_time_ms' => 0,
            ];
        }

        // Get recent views for this page
        try {
            $recentViews = PageView::where('url_path', $urlPath)
                ->with('visitor')
                ->orderByDesc('viewed_at')
                ->limit(20)
                ->get();
        } catch (\Exception $e) {
            $recentViews = collect();
        }

        return view('kai-personalize::analytics.page-detail', [
            'title' => __('kai-personalize::messages.analytics.pages.title').': '.$urlPath,
            'urlPath' => $urlPath,
            'stats' => $stats,
            'recentViews' => $recentViews,
        ]);
    }

    protected function getPageStats(string $urlPath): array
    {
        return array_merge([
            'total_views' => PageView::where('url_path', $urlPath)->count(),
            'unique_visitors' => PageView::where('url_path', $urlPath)->distinct('visitor_id')->count('visitor_id'),
        ], $this->getPageBehaviour($urlPath));
    }

    protected function getPageAnalytics()
    {
        $paginator = PageView::selectRaw('
            url_path,
            entry_slug,
            entry_title,
            collection_handle,
            COUNT(*) as views,
            COUNT(DISTINCT visitor_id) as unique_visitors,
            MIN(viewed_at) as first_view,
            MAX(viewed_at) as last_view
        ')
            ->groupBy('url_path', 'entry_slug', 'entry_title', 'collection_handle')
            ->orderByDesc('views')
            ->paginate(50);

        // Transform the collection to cast date strings to Carbon instances and format them
        $paginator->getCollection()->transform(function ($item) {
            $item->first_view = $item->first_view ? Carbon::parse($item->first_view)->format('M d, Y H:i') : null;
            $item->last_view = $item->last_view ? Carbon::parse($item->last_view)->diffForHumans() : null;

            return $item;
        });

        return $paginator;
    }

    /**
     * Average scroll depth and reading time for one page, in a single query.
     *
     * Was two queries that hydrated every matching Event just to average them
     * in PHP.
     */
    protected function getPageBehaviour(string $urlPath): array
    {
        $connection = (new Event)->getConnection();

        $depth = JsonAggregate::number($connection, 'event_data', 'max_depth');
        $duration = JsonAggregate::number($connection, 'event_data', 'duration_ms');

        // COALESCE, rather than letting SQL skip NULLs: PHP's avg(fn => $x ?? 0)
        // counted rows without the key as 0 in both numerator and denominator.
        // Without it the denominator shrinks and the average comes out higher.
        $row = Event::query()
            ->whereIn('event_type', ['scroll_depth', 'reading_time'])
            ->where('event_data->url', $urlPath)
            ->selectRaw("
                AVG(CASE WHEN event_type = 'scroll_depth' THEN COALESCE({$depth}, 0) END) as avg_scroll_depth,
                AVG(CASE WHEN event_type = 'reading_time' THEN COALESCE({$duration}, 0) END) as avg_reading_time_ms
            ")
            ->toBase()
            ->first();

        return [
            'avg_scroll_depth' => (float) ($row->avg_scroll_depth ?? 0),
            'avg_reading_time_ms' => (int) ($row->avg_reading_time_ms ?? 0),
        ];
    }
}
