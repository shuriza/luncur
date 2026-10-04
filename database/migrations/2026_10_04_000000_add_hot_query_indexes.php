<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the queries the application actually runs.
 *
 * Each index here backs a query whose predicate is not covered by an existing
 * index, so without it the database scans the whole table:
 *
 *  - the deployment reaper looks for `processing` rows whose heartbeat is old,
 *    across every project, so it cannot use the `(project_id, status)` index;
 *  - the trash page lists soft-deleted projects ordered by `deleted_at`, and the
 *    purge command selects by the same column;
 *  - the platform audit filters by `action` and orders by recency.
 *
 * These are additive and reversible. They do not change any query's result.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The reaper's predicate is status + heartbeat across all projects. A
        // leading `status` column lets the index serve the equality and the
        // range in one seek.
        Schema::table('deployments', function (Blueprint $table): void {
            $table->index(['status', 'heartbeat_at']);
        });

        // Both the trash listing and the purge sweep select soft-deleted rows by
        // `deleted_at`; the listing also orders by it.
        Schema::table('projects', function (Blueprint $table): void {
            $table->index('deleted_at');
        });

        // The operator audit filter is optional; when present it is an equality
        // on `action` followed by a descending scan.
        Schema::table('activity_events', function (Blueprint $table): void {
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropIndex(['status', 'heartbeat_at']);
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropIndex(['deleted_at']);
        });

        Schema::table('activity_events', function (Blueprint $table): void {
            $table->dropIndex(['action', 'created_at']);
        });
    }
};
