<?php

namespace KeyAgency\KaiPersonalize\Support;

use DateTimeInterface;
use Illuminate\Support\Collection;
use KeyAgency\KaiPersonalize\Models\Visitor;

/**
 * Engagement metrics for every visitor in a fixed number of queries.
 *
 * Replaces the 1+3N of Visitor::engagementScore() with 3 queries (no window)
 * or 4 (windowed). The score itself comes from
 * Visitor::calculateEngagementScore(), so the dashboard and the visitor detail
 * page cannot drift apart.
 */
class EngagementScores
{
    protected function __construct(protected ?DateTimeInterface $since = null) {}

    public static function since(?DateTimeInterface $since = null): self
    {
        return new self($since);
    }

    /**
     * @return Collection<int, array{visits: int, page_views: int, reading_time_ms: float, max_scroll_depth: float, score: int}>
     *                                                                                                                           keyed by visitor id, in ascending id order
     */
    public function metrics(): Collection
    {
        $db = (new Visitor)->getConnection();

        // Candidates. The orderBy makes the tie-break deterministic: sortByDesc
        // is stable as of PHP 8, so equal scores keep id order. The old code had
        // no ORDER BY and leaned on whatever InnoDB happened to return.
        $visitors = $db->table('kai_personalize_visitors')
            ->select('id')
            ->when($this->since, fn ($q) => $q->where('last_visit_at', '>=', $this->since))
            ->orderBy('id')
            ->get();

        $pageViews = $db->table('kai_personalize_page_views')
            ->selectRaw('visitor_id, COUNT(*) as page_views')
            ->when($this->since, fn ($q) => $q->where('viewed_at', '>=', $this->since))
            ->groupBy('visitor_id')
            ->pluck('page_views', 'visitor_id');

        // Reading time and scroll depth in one pass over the events table.
        // No ELSE on the CASE: the value stays NULL so MAX is not polluted by
        // the reading_time rows, matching what `?? 0` does on an empty set.
        $duration = JsonAggregate::number($db, 'event_data', 'duration_ms');
        $depth = JsonAggregate::number($db, 'event_data', 'max_depth');

        $behaviour = $db->table('kai_personalize_events')
            ->selectRaw("visitor_id,
                SUM(CASE WHEN event_type = 'reading_time' THEN {$duration} END) as reading_time_ms,
                MAX(CASE WHEN event_type = 'scroll_depth' THEN {$depth} END) as max_scroll_depth")
            ->whereIn('event_type', ['reading_time', 'scroll_depth'])
            ->when($this->since, fn ($q) => $q->where('created_at', '>=', $this->since))
            ->groupBy('visitor_id')
            ->get()
            ->keyBy('visitor_id');

        // Sessions, not the visit_count column on the visitor row. That counter
        // cannot be scoped to a period, and the two disagree for about 5% of
        // visitors — which would make the same data score differently depending
        // on the selected window. Counting sessions keeps the score consistent
        // and monotonic: a wider window can only raise it.
        $sessions = $db->table('kai_personalize_visitor_sessions')
            ->selectRaw('visitor_id, COUNT(*) as sessions')
            ->when($this->since, fn ($q) => $q->where('started_at', '>=', $this->since))
            ->groupBy('visitor_id')
            ->pluck('sessions', 'visitor_id');

        return $visitors->mapWithKeys(function ($row) use ($pageViews, $behaviour, $sessions) {
            $aggregate = $behaviour->get($row->id);

            $visits = (int) ($sessions[$row->id] ?? 0);
            $views = (int) ($pageViews[$row->id] ?? 0);
            $reading = (float) ($aggregate->reading_time_ms ?? 0);
            $scroll = (float) ($aggregate->max_scroll_depth ?? 0);

            return [$row->id => [
                'visits' => $visits,
                'page_views' => $views,
                'reading_time_ms' => $reading,
                'max_scroll_depth' => $scroll,
                'score' => Visitor::calculateEngagementScore($visits, $views, $reading, $scroll),
            ]];
        });
    }

    public function top(int $limit = 10): Collection
    {
        return $this->metrics()->sortByDesc('score')->take($limit);
    }
}
