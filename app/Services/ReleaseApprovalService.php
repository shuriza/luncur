<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ReleaseApproval;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The review gate a project can put in front of publication.
 *
 * Two rules shape the whole class:
 *
 *  - An approval belongs to one immutable revision *and* to the serving
 *    configuration requested with it. Either changing means the decision no
 *    longer applies, because what gets published is not what was reviewed.
 *  - The gate is opt-in per project. A project that never turned it on
 *    publishes exactly as it always has, so shipping this cannot change
 *    behaviour for anyone who did not ask.
 */
class ReleaseApprovalService
{
    public function requiresApproval(Project $project): bool
    {
        return (bool) $project->requires_release_approval;
    }

    /**
     * Whether this actor may decide on requests, rather than only make them.
     *
     * An editor who can publish can also request; deciding is deliberately
     * narrower, or the gate is a formality: the person it exists to check
     * would simply approve their own work.
     */
    public function canReview(Project $project, User $actor): bool
    {
        return $project->user_id === $actor->id
            || $project->members()->where('user_id', $actor->id)->where('role', ProjectMember::ROLE_ADMIN)->exists();
    }

    /**
     * The approval that currently permits publishing this revision, if any.
     *
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     */
    public function validApprovalFor(Project $project, Deployment $deployment, array $configuration): ?ReleaseApproval
    {
        if (! $this->requiresApproval($project)) {
            return null;
        }

        $approval = ReleaseApproval::query()
            ->where('project_id', $project->id)
            ->where('deployment_id', $deployment->id)
            ->where('status', ReleaseApproval::STATUS_APPROVED)
            ->first();

        if (! $approval instanceof ReleaseApproval) {
            return null;
        }

        // The revision matches but the serving configuration does not: this
        // approval was never granted for what is about to be published.
        return hash_equals($approval->configuration_hash, $this->hashConfiguration($configuration))
            ? $approval
            : null;
    }

    /**
     * Assert that publishing this revision with this configuration is allowed.
     *
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     *
     * @throws ValidationException
     */
    public function assertPublishable(Project $project, Deployment $deployment, array $configuration): void
    {
        if (! $this->requiresApproval($project)) {
            return;
        }

        if (! $deployment->isReady()) {
            throw ValidationException::withMessages([
                'deployment_id' => $deployment->isFailed()
                    ? 'Revisi ini gagal disiapkan, jadi tidak bisa diminta untuk dirilis.'
                    : 'Revisi ini masih disiapkan. Tunggu sampai selesai.',
            ]);
        }

        $approval = $this->validApprovalFor($project, $deployment, $configuration);
        if ($approval instanceof ReleaseApproval) {
            return;
        }

        $pending = ReleaseApproval::query()
            ->where('project_id', $project->id)
            ->where('deployment_id', $deployment->id)
            ->where('status', ReleaseApproval::STATUS_PENDING)
            ->exists();

        throw ValidationException::withMessages([
            'approval' => $pending
                ? 'Revisi ini menunggu peninjauan. Pemilik atau admin harus menyetujuinya lebih dulu.'
                : 'Revisi ini belum disetujui. Minta peninjauan rilis lebih dulu.',
        ]);
    }

    /**
     * Ask for a revision to be published.
     *
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     */
    public function request(Project $project, User $actor, Deployment $deployment, array $configuration, ?string $note = null): ReleaseApproval
    {
        abort_unless($deployment->project_id === $project->id, 404);

        if (! $deployment->isReady()) {
            throw ValidationException::withMessages([
                'deployment_id' => $deployment->isFailed()
                    ? 'Revisi ini gagal disiapkan, jadi tidak bisa diminta untuk dirilis.'
                    : 'Revisi ini masih disiapkan. Tunggu sampai selesai.',
            ]);
        }

        $hash = $this->hashConfiguration($configuration);

        return DB::transaction(function () use ($project, $actor, $deployment, $hash, $note): ReleaseApproval {
            // A rejected request stays on the record, so re-requesting the same
            // revision has to replace it rather than collide with the unique
            // index. An already-pending request is returned as-is: asking twice
            // is not two requests.
            $existing = ReleaseApproval::query()
                ->where('deployment_id', $deployment->id)
                ->whereIn('status', [ReleaseApproval::STATUS_PENDING, ReleaseApproval::STATUS_REJECTED])
                ->lockForUpdate()
                ->first();

            if ($existing instanceof ReleaseApproval && $existing->isPending()
                && hash_equals($existing->configuration_hash, $hash)) {
                return $existing;
            }

            if ($existing instanceof ReleaseApproval) {
                $existing->forceFill([
                    'status' => ReleaseApproval::STATUS_PENDING,
                    'requested_by' => $actor->id,
                    'configuration_hash' => $hash,
                    'note' => $note,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'rejection_reason' => null,
                ])->save();

                $this->record($project, $actor, 'release_approval_requested', $deployment, [
                    'replaced' => $existing->id,
                ]);

                return $existing;
            }

            $approval = ReleaseApproval::query()->create([
                'project_id' => $project->id,
                'deployment_id' => $deployment->id,
                'requested_by' => $actor->id,
                'status' => ReleaseApproval::STATUS_PENDING,
                'configuration_hash' => $hash,
                'note' => $note,
            ]);

            $this->record($project, $actor, 'release_approval_requested', $deployment, ['approval_id' => $approval->id]);

            return $approval;
        });
    }

    public function approve(Project $project, User $actor, ReleaseApproval $approval): ReleaseApproval
    {
        $this->assertReviewable($project, $actor, $approval);

        return DB::transaction(function () use ($project, $actor, $approval): ReleaseApproval {
            $fresh = $this->lockApproval($approval);
            $this->assertStillPending($fresh);

            $fresh->forceFill([
                'status' => ReleaseApproval::STATUS_APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ])->save();

            $this->record($project, $actor, 'release_approved', $fresh->deployment, ['approval_id' => $fresh->id]);

            return $fresh;
        });
    }

    public function reject(Project $project, User $actor, ReleaseApproval $approval, string $reason): ReleaseApproval
    {
        $this->assertReviewable($project, $actor, $approval);

        return DB::transaction(function () use ($project, $actor, $approval, $reason): ReleaseApproval {
            $fresh = $this->lockApproval($approval);
            $this->assertStillPending($fresh);

            $fresh->forceFill([
                'status' => ReleaseApproval::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            $this->record($project, $actor, 'release_rejected', $fresh->deployment, [
                'approval_id' => $fresh->id,
            ]);

            return $fresh;
        });
    }

    /**
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     */
    public function hashConfiguration(array $configuration): string
    {
        $normalized = [
            'routing' => $configuration['routing'] ?? 'static',
            'not_found' => $configuration['not_found'] ?? null,
            'redirects' => $configuration['redirects'] ?? [],
        ];

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    private function assertReviewable(Project $project, User $actor, ReleaseApproval $approval): void
    {
        abort_unless($approval->project_id === $project->id, 404);

        if (! $this->canReview($project, $actor)) {
            abort(403, 'Hanya pemilik atau admin proyek yang dapat meninjau permintaan rilis.');
        }
    }

    /**
     * Re-read the row under a lock: two reviewers acting on the same request
     * must not both succeed, and the second must see the first's decision.
     */
    private function lockApproval(ReleaseApproval $approval): ReleaseApproval
    {
        $fresh = ReleaseApproval::query()->whereKey($approval->id)->lockForUpdate()->first();

        abort_unless($fresh instanceof ReleaseApproval, 404);

        return $fresh;
    }

    private function assertStillPending(ReleaseApproval $approval): void
    {
        if (! $approval->isPending()) {
            throw ValidationException::withMessages([
                'approval' => 'Permintaan ini sudah diputuskan sebelumnya.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(Project $project, User $actor, string $action, ?Deployment $deployment, array $details): void
    {
        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'details' => $details + ['deployment_id' => $deployment?->id],
        ]);
    }
}
