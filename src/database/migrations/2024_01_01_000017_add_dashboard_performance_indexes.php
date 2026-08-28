<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('kai_personalize_visitors', function (Blueprint $table) {
            // Candidate selection for the period filter and the ORDER BY of
            // getRecentVisitors(); both run on last_visit_at.
            $table->index('last_visit_at', 'kai_visitors_last_visit_idx');
            $table->index('first_visit_at', 'kai_visitors_first_visit_idx');
        });

        Schema::table('kai_personalize_visitor_sessions', function (Blueprint $table) {
            $table->index('started_at', 'kai_sessions_started_idx');
            // active_sessions: WHERE ended_at IS NULL AND updated_at >= ?.
            // A lone index on ended_at is worthless at two distinct values;
            // composite lets MySQL use the IS NULL branch as a prefix and
            // range-scan updated_at inside it.
            $table->index(['ended_at', 'updated_at'], 'kai_sessions_open_activity_idx');
        });

        Schema::table('kai_personalize_events', function (Blueprint $table) {
            // WHERE event_type IN (...) GROUP BY visitor_id, the unwindowed
            // path of EngagementScores. The existing (event_type, created_at)
            // already covers the windowed one.
            $table->index(['event_type', 'visitor_id'], 'kai_events_type_visitor_idx');
        });
    }

    public function down()
    {
        Schema::table('kai_personalize_visitors', function (Blueprint $table) {
            $table->dropIndex('kai_visitors_last_visit_idx');
            $table->dropIndex('kai_visitors_first_visit_idx');
        });

        Schema::table('kai_personalize_visitor_sessions', function (Blueprint $table) {
            $table->dropIndex('kai_sessions_started_idx');
            $table->dropIndex('kai_sessions_open_activity_idx');
        });

        Schema::table('kai_personalize_events', function (Blueprint $table) {
            $table->dropIndex('kai_events_type_visitor_idx');
        });
    }
};
