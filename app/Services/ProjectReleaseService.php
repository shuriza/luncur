<?php

namespace App\Services;

use App\Exceptions\StaleProjectException;
use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Release;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owns the published side of a project: which immutable release is served,
 * the serving configuration captured with it, and the audit trail around it.
 *
 * Publication never mutates files. It moves a pointer under an optimistic
 * version check so a stale tab cannot silently overwrite newer work.
 */
class ProjectReleaseService
{
    public function __construct(
        private SiteDeploymentService $deployments,
        private ReleaseApprovalService $approvals,
    ) {}

    /**
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     */
    public function publish(
        Project $project,
        User $actor,
        Deployment $deployment,
        array $configuration,
        ?int $expectedVersion,
        ?string $note = null,
        string $action = 'publish',
    ): Release {
        abort_unless($deployment->project_id === $project->id, 404);
        abort_unless($actor->id === $project->user_id
            || $project->members()->where('user_id', $actor->id)->whereIn('role', [ProjectMember::ROLE_ADMIN, ProjectMember::ROLE_EDITOR])->exists(), 403);

        // A revision is created before its files exist, so publishing one that
        // is still processing — or that failed — would release an empty site.
        if (! $deployment->isReady()) {
            throw ValidationException::withMessages([
                'deployment_id' => $deployment->isFailed()
                    ? 'Revisi ini gagal disiapkan, jadi tidak bisa dipublikasikan.'
                    : 'Revisi ini masih disiapkan. Tunggu sampai selesai.',
            ]);
        }

        // The review gate, when the project turned it on. It is checked here —
        // in the one funnel every publish path already goes through — rather
        // than in each controller, so neither the dashboard, the CI API, nor a
        // reconfigure can reach publication by taking a different door. The
        // gate sees the normalized configuration, because that is what will
        // actually be served.
        $normalized = $this->normalizeConfiguration($configuration, $deployment);

        $this->approvals->assertPublishable($project, $deployment, $normalized);

        return DB::transaction(function () use ($project, $actor, $deployment, $normalized, $expectedVersion, $note, $action): Release {
            $current = $this->lockProject($project, $expectedVersion);

            // Re-check the gate after taking the project lock. The first check
            // protects the normal path; this one closes the race where an owner
            // enables review after validation but before the release pointer is
            // written.
            $this->approvals->assertPublishable($current, $deployment, $normalized);

            $release = $project->releases()->create([
                'deployment_id' => $deployment->id,
                'actor_id' => $actor->id,
                'configuration' => $normalized,
                'action' => $action,
                'note' => $note,
            ]);

            $this->applyPointer($project, $current->lock_version, [
                'published_release_id' => $release->id,
            ]);

            $this->record($project, $actor, $action, [
                'release_id' => $release->id,
                'deployment_id' => $deployment->id,
                'file_count' => $deployment->file_count,
                'total_size' => $deployment->total_size,
            ]);

            return $release;
        });
    }

    public function unpublish(Project $project, User $actor, ?int $expectedVersion): void
    {
        abort_unless($actor->id === $project->user_id
            || $project->members()->where('user_id', $actor->id)->whereIn('role', [ProjectMember::ROLE_ADMIN, ProjectMember::ROLE_EDITOR])->exists(), 403);
        DB::transaction(function () use ($project, $actor, $expectedVersion): void {
            $current = $this->lockProject($project, $expectedVersion);

            $release = $current->publishedRelease;

            if (! $release instanceof Release) {
                throw ValidationException::withMessages([
                    'publish' => 'Website ini belum memiliki rilis publik.',
                ]);
            }

            /*
             * The release being dropped is the only record of how the site was
             * served. Keeping its configuration on the project means the next
             * publish — which the dashboard sends without a configuration
             * block — resumes the routing and 404 document that were in force,
             * instead of reverting to the installation default.
             */
            $this->applyPointer($project, $current->lock_version, [
                'published_release_id' => null,
                'configuration' => json_encode([
                    'routing' => $release->routing(),
                    'not_found' => $release->notFoundDocument(),
                    'redirects' => $release->configuration['redirects'] ?? [],
                ], JSON_THROW_ON_ERROR),
            ]);

            $this->record($project, $actor, 'unpublish', [
                'release_id' => $release->id,
            ]);
        });
    }

    /**
     * Change serving configuration by publishing a new release that points at
     * the currently published deployment. Existing releases stay untouched.
     *
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     */
    public function reconfigure(Project $project, User $actor, array $configuration, ?int $expectedVersion): Release
    {
        $release = $project->publishedRelease;
        if ($release === null) {
            throw ValidationException::withMessages([
                'configuration' => 'Publikasikan website terlebih dahulu sebelum mengubah pengaturan rilis.',
            ]);
        }

        return $this->publish(
            project: $project,
            actor: $actor,
            deployment: $release->deployment,
            configuration: $configuration,
            expectedVersion: $expectedVersion,
            action: 'reconfigure',
        );
    }

    /**
     * Copy a historical deployment back into the working space as a new
     * immutable snapshot. Never touches the published release.
     *
     * @param  list<string>|null  $paths  null restores the whole snapshot
     */
    public function restoreToWorking(
        Project $project,
        User $actor,
        Deployment $source,
        ?array $paths,
        ?int $expectedVersion,
    ): Deployment {
        abort_unless($source->project_id === $project->id, 404);

        $deployment = $this->deployments->snapshotDeployment(
            project: $project,
            actor: $actor,
            source: $source,
            paths: $paths,
            expectedVersion: $expectedVersion,
            note: $paths === null
                ? 'Memulihkan snapshot lengkap ke ruang kerja.'
                : 'Memulihkan file terpilih ke ruang kerja.',
            sourceLabel: 'restore',
        );

        $this->record($project, $actor, $paths === null ? 'restore_snapshot' : 'restore_files', [
            'from_deployment_id' => $source->id,
            'deployment_id' => $deployment->id,
            'paths' => $paths,
        ]);

        return $deployment;
    }

    public function suspend(Project $project, User $actor, string $reason): void
    {
        $this->flipSuspension($project, $actor, 'suspend', [
            'suspended_at' => now(),
            'suspension_reason' => $reason,
        ], ['reason' => $reason]);
    }

    public function resume(Project $project, User $actor): void
    {
        $this->flipSuspension($project, $actor, 'resume', [
            'suspended_at' => null,
            'suspension_reason' => null,
        ], []);
    }

    /**
     * Toggle suspension under the same optimistic-concurrency rule as every
     * other project mutation.
     *
     * `forceFill(...)->save()` bumped the lock version from a value read outside
     * any transaction, so a suspend racing a publish would silently discard the
     * loser's write and still advance the version — leaving both writers
     * believing they had succeeded.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $details
     */
    private function flipSuspension(Project $project, User $actor, string $action, array $attributes, array $details): void
    {
        DB::transaction(function () use ($project, $actor, $action, $attributes, $details): void {
            $current = $this->lockProject($project, null);

            $this->applyPointer($project, $current->lock_version, $attributes);
            $this->record($project, $actor, $action, $details);
        });
    }

    /**
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     * @return array{routing: string, not_found: string|null, redirects: list<array{from: string, to: string, status: int}>}
     */
    private function normalizeConfiguration(array $configuration, Deployment $deployment): array
    {
        $routing = $configuration['routing'] ?? 'static';
        $notFound = $configuration['not_found'] ?? null;

        if ($routing === 'spa') {
            $routing = 'spa';
        } elseif ($routing === 'static') {
            $routing = 'static';
        } else {
            throw ValidationException::withMessages([
                'configuration' => 'Mode routing hanya mendukung static atau spa.',
            ]);
        }

        if (is_string($notFound) && $notFound !== '') {
            $normalized = ltrim(str_replace('\\', '/', $notFound), '/');
            $exists = $deployment->files()->where('path', $normalized)->exists();
            if (! $exists) {
                throw ValidationException::withMessages([
                    'configuration' => "Halaman 404 {$normalized} tidak ada pada deployment ini.",
                ]);
            }

            $notFound = $normalized;
        } else {
            $notFound = null;
        }

        return [
            'routing' => $routing,
            'not_found' => $notFound,
            'redirects' => app(RedirectRules::class)->normalize($configuration['redirects'] ?? []),
        ];
    }

    private function lockProject(Project $project, ?int $expectedVersion): Project
    {
        $current = Project::whereKey($project->id)->lockForUpdate()->first();
        if (! $current instanceof Project) {
            abort(404);
        }

        if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
            throw StaleProjectException::forField('base_version');
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function applyPointer(Project $project, int $version, array $attributes): void
    {
        $updated = Project::whereKey($project->id)
            ->where('lock_version', $version)
            ->update([...$attributes, 'lock_version' => $version + 1]);

        if ($updated !== 1) {
            throw StaleProjectException::forField('base_version');
        }

        $project->refresh();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(Project $project, User $actor, string $action, array $details): void
    {
        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'details' => $details,
        ]);
    }
}
