<?php

namespace KeyAgency\KaiPersonalize\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Visitor extends Model
{
    protected $table = 'kai_personalize_visitors';

    protected $fillable = [
        'fingerprint_hash',
        'session_id',
        'first_visit_at',
        'last_visit_at',
        'visit_count',
    ];

    protected $casts = [
        'first_visit_at' => 'datetime',
        'last_visit_at' => 'datetime',
        'visit_count' => 'integer',
    ];

    /**
     * Attribute types accepted by the attribute_type enum column.
     * Anything outside this list is stored as 'external' so an unknown
     * type can never truncate the column under MySQL strict mode.
     */
    public const ATTRIBUTE_TYPES = ['personal', 'computed', 'external', 'technical'];

    public function sessions(): HasMany
    {
        return $this->hasMany(VisitorSession::class);
    }

    public function attributes(): HasMany
    {
        return $this->hasMany(VisitorAttribute::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(Log::class);
    }

    public function pageViews(): HasMany
    {
        return $this->hasMany(PageView::class);
    }

    public function segments(): BelongsToMany
    {
        // No withTimestamps(): the pivot has assigned_at but no created_at /
        // updated_at, so attach() would send columns that do not exist.
        return $this->belongsToMany(Segment::class, 'kai_personalize_segment_visitor')
            ->withPivot('assigned_at');
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * Get visitor by fingerprint hash
     */
    public static function findByFingerprint(string $fingerprint): ?self
    {
        return static::where('fingerprint_hash', $fingerprint)->first();
    }

    /**
     * Find the visitor for a fingerprint, creating it on first sight.
     *
     * Deliberately does not touch visit_count: this runs on every page view.
     * Use registerVisit() when a new session starts.
     */
    public static function resolve(string $fingerprint, ?string $sessionId = null): self
    {
        $visitor = static::firstOrCreate(
            ['fingerprint_hash' => $fingerprint],
            [
                'session_id' => $sessionId,
                'first_visit_at' => now(),
                'last_visit_at' => now(),
                'visit_count' => 1,
            ]
        );

        if (! $visitor->wasRecentlyCreated) {
            $visitor->update(['last_visit_at' => now()]);
        }

        return $visitor;
    }

    /**
     * Record a new visit. Called once per session, never per page view.
     *
     * This used to sit inside createOrUpdate(), which ran on every page view.
     * It went unnoticed because the session key was stale after a rename, so
     * every page view created a fresh row that was merged away again — the
     * counter never moved off 1. Fixing that lookup without splitting this out
     * would have made the column count page views instead of visits.
     */
    public function registerVisit(): void
    {
        $this->update([
            'last_visit_at' => now(),
            'visit_count' => $this->visit_count + 1,
        ]);
    }

    /**
     * Get visitor attribute value
     */
    public function getVisitorAttribute(string $key, $default = null, ?int $sessionId = null)
    {
        $query = $this->attributes()
            ->where('attribute_key', $key)
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });

        if ($sessionId !== null) {
            $query->where('session_id', $sessionId);
        }

        $attribute = $query->latest()->first();

        return $attribute ? $attribute->attribute_value : $default;
    }

    /**
     * Set visitor attribute value
     *
     * Empty values are never stored: attribute_value is NOT NULL, and an
     * absent value carries no meaning worth a row. Returns null when the
     * value was rejected.
     */
    public function setVisitorAttribute(string $key, $value, ?string $type = 'personal', ?\DateTimeInterface $expiresAt = null, ?int $sessionId = null): ?VisitorAttribute
    {
        if ($value === null || $value === [] || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! in_array($type, self::ATTRIBUTE_TYPES, true)) {
            $type = 'external';
        }

        $matchCriteria = ['attribute_key' => $key];

        if ($sessionId !== null) {
            $matchCriteria['session_id'] = $sessionId;
        }

        return $this->attributes()->updateOrCreate(
            $matchCriteria,
            [
                'attribute_value' => $value,
                'attribute_type' => $type,
                'expires_at' => $expiresAt,
                'session_id' => $sessionId,
            ]
        );
    }

    /**
     * Engagement metrics supplied up front by withEngagementMetrics().
     *
     * @var array{0: int, 1: int, 2: float|int|string, 3: float|int|string}|null
     */
    protected $preloadedEngagementMetrics = null;

    /**
     * Hand engagementScore() its four ingredients so it does not have to query
     * for them. Opt-in per instance; nothing breaks when it is not called.
     */
    public function withEngagementMetrics(int $pageViews, $readingTimeMs, $maxScrollDepth, ?int $visits = null): static
    {
        $this->preloadedEngagementMetrics = [
            $visits ?? $this->sessions()->count(),
            $pageViews,
            $readingTimeMs,
            $maxScrollDepth,
        ];

        return $this;
    }

    /**
     * The engagement formula, and the only place it lives.
     *
     * The dashboard aggregates the four values in SQL and calls this directly;
     * engagementScore() below fetches them per visitor and calls the same thing.
     *
     * - Visit frequency (0-30), page views (0-25),
     *   reading time (0-25), scroll depth (0-20), capped at 100.
     *
     * Reading time and scroll depth arrive as numeric strings from SQL and as
     * ints from PHP, hence the float cast before dividing.
     */
    public static function calculateEngagementScore(int $visits, int $pageViews, $readingTimeMs, $maxScrollDepth): int
    {
        $score = min($visits * 3, 30)
            + min($pageViews * 2, 25)
            + min(intval(((float) $readingTimeMs) / 10000), 25)
            + min(intval(((float) $maxScrollDepth) / 5), 20);

        return min(intval($score), 100);
    }

    /**
     * Engagement score from 0-100.
     *
     * Without preloaded metrics this costs three queries. That path stays
     * intact deliberately: it is the reference implementation the dashboard
     * is verified against.
     */
    public function engagementScore(): int
    {
        if ($this->preloadedEngagementMetrics !== null) {
            return static::calculateEngagementScore(...$this->preloadedEngagementMetrics);
        }

        return static::calculateEngagementScore(
            // Sessions, not visit_count: the dashboard counts the same way, and
            // the two columns disagree for roughly 5% of visitors.
            $this->sessions()->count(),
            $this->pageViews()->count(),
            $this->events()
                ->where('event_type', 'reading_time')
                ->get()
                ->sum(fn ($event) => $event->event_data['duration_ms'] ?? 0),
            $this->events()
                ->where('event_type', 'scroll_depth')
                ->get()
                ->max(fn ($event) => $event->event_data['max_depth'] ?? 0),
        );
    }

    /**
     * Get behavioral summary data
     */
    public function behavioralSummary(): array
    {
        // Load once instead of querying four times; costs nothing extra when
        // the relation is already eager loaded.
        $events = $this->relationLoaded('events') ? $this->events : $this->events()->get();

        return [
            'max_scroll_depth' => $events->where('event_type', 'scroll_depth')
                ->max(fn ($event) => $event->event_data['max_depth'] ?? 0) ?? 0,
            'total_reading_time_ms' => $events->where('event_type', 'reading_time')
                ->sum(fn ($event) => $event->event_data['duration_ms'] ?? 0),
            'total_clicks' => $events->where('event_type', 'click')->count(),
            'total_events' => $events->count(),
        ];
    }
}
