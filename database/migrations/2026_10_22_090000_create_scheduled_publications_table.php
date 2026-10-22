<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publication that happens later, without anyone being at the keyboard.
 *
 * The row records an intent, not a background timer: nothing is published by
 * scheduling, and the revision is chosen now so the thing that eventually goes
 * live is the immutable snapshot that was picked. The serving configuration is
 * captured alongside it for the same reason — a routing change made while the
 * schedule waits must not silently alter what gets published.
 *
 * `last_error` is deliberately separate from `status`. A blocked schedule stays
 * `pending` and carries why its last run skipped, because the common blockers
 * (a suspended site, a review that has not been granted) are reversible; only a
 * permanent problem terminates the row as `failed`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_publications', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('deployment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('publish_at');
            $table->string('status', 20);
            $table->json('configuration');
            $table->text('note')->nullable();
            // Set when a run publishes, so the outcome is traceable to a release.
            $table->foreignUlid('published_release_id')->nullable()->constrained('releases')->nullOnDelete();
            $table->text('last_error')->nullable();
            $table->timestamps();

            // The runner asks "what is due?" once a minute, so the due query is
            // the hot one: status first, then the time it is waiting on.
            $table->index(['status', 'publish_at']);
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_publications');
    }
};
