<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opt-in review before a revision can be published.
 *
 * The flag defaults to false, which is what makes this safe to ship: every
 * project that exists today keeps publishing exactly as it does now. Turning
 * the gate on is a decision the owner makes per project, not a change in how
 * the platform behaves.
 *
 * An approval is bound to one immutable deployment and to the serving
 * configuration that was requested with it. It is not a standing permission to
 * publish: a later revision, or a changed routing, needs its own approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->boolean('requires_release_approval')->default(false);
        });

        Schema::create('release_approvals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('deployment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20);
            // The configuration the approval was granted for. Publishing with a
            // different routing or 404 document must not be able to reuse it.
            $table->string('configuration_hash', 64);
            $table->text('note')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            // One live request per revision: a second editor asking for the same
            // thing does not create a duplicate, and a retry is idempotent.
            $table->unique(['deployment_id', 'status'], 'release_approvals_deployment_status_unique');
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_approvals');

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('requires_release_approval');
        });
    }
};
