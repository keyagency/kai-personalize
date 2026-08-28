<?php

namespace KeyAgency\KaiPersonalize\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use KeyAgency\KaiPersonalize\Models\Visitor;
use KeyAgency\KaiPersonalize\Services\FingerprintService;

/**
 * Removes visitor rows that never became an identity.
 *
 * Two kinds accumulated before the fixes that stopped producing them: crawler
 * hits, which never run the tracker and so never get past temp_, and the empty
 * leftovers of a merge that the old delete guard did not recognise. On one
 * production install they were 94% of the table.
 *
 * Reports by default and deletes only with --apply, because the selection is
 * the risky part here: every foreign key cascades, so one wrong WHERE takes
 * sessions, page views, events and attributes with it.
 */
class CleanupFingerprints extends Command
{
    protected $signature = 'kai:cleanup-fingerprints
                          {--apply : Actually delete. Without this the command only reports}
                          {--dry-run : Explicit no-op; reporting is the default anyway}
                          {--unidentified : Also remove non-bot temp_ visitors without events}
                          {--min-age=7 : Never touch a visitor seen in the last N days}
                          {--chunk=500 : Rows per delete batch}';

    protected $description = 'Remove provisional visitor records that never became a real identity';

    public function handle(FingerprintService $fingerprints)
    {
        $apply = $this->option('apply');
        $minAge = (int) $this->option('min-age');
        $cutoff = now()->subDays($minAge);

        $this->info('Scanning for provisional visitors'.($apply ? '' : ' (report only)').'...');
        $this->newLine();

        $categories = [
            'orphaned merge leftovers' => $this->orphanedQuery($cutoff),
            'bot visitors' => $this->botQuery($cutoff),
        ];

        if ($this->option('unidentified')) {
            $categories['unidentified visitors'] = $this->unidentifiedQuery($cutoff);
        }

        $total = 0;
        $rows = [];

        foreach ($categories as $label => $query) {
            $ids = (clone $query)->pluck('id');
            $total += $ids->count();

            $rows[] = [
                $label,
                $ids->count(),
                $this->countRelated('kai_personalize_visitor_sessions', $ids),
                $this->countRelated('kai_personalize_page_views', $ids),
                $this->countRelated('kai_personalize_events', $ids),
                $this->countRelated('kai_personalize_visitor_attributes', $ids),
            ];
        }

        $this->table(['category', 'visitors', 'sessions', 'page views', 'events', 'attributes'], $rows);

        if (! $this->option('unidentified')) {
            $skipped = $this->unidentifiedQuery($cutoff)->count();
            if ($skipped > 0) {
                $this->line("  {$skipped} unidentified temp_ visitors left alone. These are people whose");
                $this->line('  tracker never fired — an ad blocker, a fast bounce, or refused consent.');
                $this->line('  Deleting them costs you their page views. Include with --unidentified.');
                $this->newLine();
            }
        }

        if ($total === 0) {
            $this->info('Nothing to clean up.');

            return 0;
        }

        if (! $apply) {
            $this->warn("Dry run. Nothing was deleted. Re-run with --apply to remove {$total} visitors.");

            return 0;
        }

        $deleted = 0;

        foreach ($categories as $label => $query) {
            $ids = (clone $query)->pluck('id');

            foreach ($ids->chunk((int) $this->option('chunk')) as $batch) {
                // Every visitor foreign key cascades, so this takes the sessions,
                // page views, events, attributes and segment links with it.
                $deleted += Visitor::whereIn('id', $batch)->delete();
            }
        }

        $this->newLine();
        $this->info("Deleted {$deleted} visitors and everything attached to them.");

        return 0;
    }

    /**
     * Emptied by a merge, then left behind: the old guard only recognised
     * temp_, so the sha256 form KaiTrack once produced stayed put. All three
     * counters are zero by definition here.
     */
    protected function orphanedQuery($cutoff)
    {
        return Visitor::query()
            ->whereRaw("fingerprint_hash REGEXP '^[0-9a-f]{64}$'")
            ->where('last_visit_at', '<', $cutoff)
            ->whereDoesntHave('events')
            ->whereDoesntHave('sessions')
            ->whereDoesntHave('pageViews');
    }

    /**
     * Crawlers. They never run JavaScript, so they never send a fingerprint and
     * stay temp_ forever — one row per request.
     */
    protected function botQuery($cutoff)
    {
        return $this->provisionalBase($cutoff)
            ->whereHas('attributes', function ($query) {
                $query->where('attribute_key', 'is_bot')
                    ->whereIn('attribute_value', ['1', 1, true]);
            });
    }

    /** Real people whose tracker never reported back. Off by default. */
    protected function unidentifiedQuery($cutoff)
    {
        return $this->provisionalBase($cutoff)
            ->whereDoesntHave('attributes', function ($query) {
                $query->where('attribute_key', 'is_bot')
                    ->whereIn('attribute_value', ['1', 1, true]);
            });
    }

    /**
     * The guards that apply to every category: never a real identity, never a
     * visitor with events, never one in a segment (that is curation), and never
     * one seen recently — their tracker may still be on its way.
     */
    protected function provisionalBase($cutoff)
    {
        return Visitor::query()
            ->where('fingerprint_hash', 'like', 'temp\_%')
            ->where('last_visit_at', '<', $cutoff)
            ->whereDoesntHave('events')
            ->whereDoesntHave('segments');
    }

    protected function countRelated(string $table, $ids): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        return DB::table($table)->whereIn('visitor_id', $ids)->count();
    }
}
