<?php

namespace App\Services;

use App\Exceptions\StaleProjectException;
use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Notifications\AccountNotifier;
use App\Support\DeploymentRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a local workspace into an immutable revision.
 *
 * The manifest and all validation happen locally, where ZIP and file operations
 * are seekable. Publishing then delegates to ContentStore: local disks use an
 * atomic directory move, while object disks upload streams under a deployment
 * prefix and remove that prefix if the database transaction fails.
 */
class DeploymentCommitter
{
    /**
     * @param  list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>  $manifest
     * @return array{0: list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>, 1: int}
     */
    public function assertManifestWithinLimits(array $manifest): array
    {
        $paths = array_map('strtolower', array_column($manifest, 'path'));
        if (! in_array('index.html', $paths, true) && ! in_array('index.htm', $paths, true)) {
            throw ValidationException::withMessages(['upload' => 'Deployment harus memiliki index.html atau index.htm.']);
        }

        $totalSize = array_sum(array_column($manifest, 'size'));

        if (count($manifest) > DeploymentRules::MAX_FILES || $totalSize > DeploymentRules::MAX_EXTRACTED_BYTES) {
            throw ValidationException::withMessages(['upload' => 'Deployment melampaui batas 2.000 file atau 50 MB.']);
        }

        return [$manifest, $totalSize];
    }

    /**
     * Commit a staging directory that already holds the final file set.
     */
    public function publishDirectory(
        Project $project,
        User $actor,
        string $staging,
        string $source,
        ?string $originalName,
        ?int $expectedVersion = null,
        ?string $note = null,
    ): Deployment {
        $manifest = app(DeploymentArchiveService::class)->manifest($staging);
        [$manifest, $totalSize] = $this->assertManifestWithinLimits($manifest);

        return $this->commitManifest(
            project: $project,
            actor: $actor,
            staging: $staging,
            manifest: $manifest,
            totalSize: $totalSize,
            source: $source,
            originalName: $originalName,
            expectedVersion: $expectedVersion,
            note: $note,
        );
    }

    /**
     * Commit an already-reserved revision from its staging directory.
     */
    public function commitStaging(Deployment $deployment, Project $project, string $staging): Deployment
    {
        $manifest = app(DeploymentArchiveService::class)->manifest($staging);
        [$manifest, $totalSize] = $this->assertManifestWithinLimits($manifest);

        return $this->commitManifest(
            project: $project,
            // The revision already carries its actor; passing it on lets the
            // commit apply the account ceiling to the reserved flow too.
            actor: $deployment->actor,
            staging: $staging,
            manifest: $manifest,
            totalSize: $totalSize,
            source: (string) $deployment->source,
            originalName: $deployment->original_name,
            expectedVersion: null,
            note: $deployment->note,
            reserved: $deployment,
        );
    }

    /**
     * @param  list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>  $manifest
     */
    private function commitManifest(
        Project $project,
        ?User $actor,
        string $staging,
        array $manifest,
        int $totalSize,
        string $source,
        ?string $originalName,
        ?int $expectedVersion,
        ?string $note,
        ?Deployment $reserved = null,
    ): Deployment {
        $finalPrefix = null;
        $published = false;
        $deployment = null;

        try {
            $deployment = DB::transaction(function () use (
                $project,
                $actor,
                $staging,
                $source,
                $originalName,
                $manifest,
                $totalSize,
                $expectedVersion,
                $note,
                $reserved,
                &$finalPrefix,
                &$published,
            ): Deployment {
                $current = Project::whereKey($project->id)->lockForUpdate()->first();
                if (! $current instanceof Project) {
                    abort(404);
                }

                /*
                 * A retried job can enter while the first attempt is still in
                 * flight, and the project lock serialises the two attempts, so
                 * the loser arrives here after the winner has committed. Without
                 * this check the loser tried to move its staging directory onto
                 * the winner's, failed, and then deleted it in the handler
                 * below — destroying a revision the database still reported as
                 * ready and the project still served.
                 */
                if ($reserved !== null) {
                    $locked = Deployment::whereKey($reserved->id)->lockForUpdate()->first();
                    if (! $locked instanceof Deployment) {
                        abort(404);
                    }

                    if ($locked->isReady()) {
                        return $locked->load('files');
                    }

                    if (! $locked->isProcessing()) {
                        throw ValidationException::withMessages([
                            'upload' => 'Revisi ini sudah dihentikan dan tidak dapat dilanjutkan.',
                        ]);
                    }

                    $reserved = $locked;
                }

                if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
                    throw StaleProjectException::forField('base_version');
                }

                /*
                 * Every path that produces a revision funnels through here, so
                 * this is the one place that can guarantee the account ceiling.
                 * The check lives inside the transaction, and the account row is
                 * locked first: a check outside the transaction would let two
                 * concurrent requests both observe the same free space.
                 *
                 * Space already held by this revision's own reservation is not
                 * charged twice.
                 */
                if ($project->user !== null) {
                    User::whereKey($project->user_id)->lockForUpdate()->first();

                    app(StorageQuotaService::class)->assertCapacity(
                        $project->user,
                        max(0, $totalSize - (int) ($reserved->reserved_size ?? 0)),
                    );
                }

                $deployment = $reserved ?? $project->deployments()->create([
                    'actor_id' => $actor?->id,
                    'source' => $source,
                    'original_name' => $originalName,
                    'file_count' => count($manifest),
                    'total_size' => $totalSize,
                    'status' => Deployment::STATUS_READY,
                    'published_at' => now(),
                    'note' => $note,
                ]);

                $finalPrefix = $this->prefix($project, $deployment);
                $store = app(ContentStore::class);

                /*
                 * A reserved deployment can be retried after a process died
                 * between publishing and committing its rows. Never overwrite
                 * an existing prefix: the idempotent ready check above owns it.
                 */
                if ($store->hasFiles($finalPrefix)) {
                    throw ValidationException::withMessages([
                        'upload' => 'Revisi ini sudah memiliki berkas. Muat ulang halaman sebelum mencoba lagi.',
                    ]);
                }

                $store->publishWorkspace($staging, $finalPrefix);
                $published = true;

                $deployment->files()->createMany($manifest);
                $deployment->forceFill([
                    'file_count' => count($manifest),
                    'total_size' => $totalSize,
                    'reserved_size' => 0,
                    'status' => Deployment::STATUS_READY,
                    'failure_reason' => null,
                    'heartbeat_at' => null,
                ])->save();

                $updated = Project::whereKey($project->id)
                    ->where('lock_version', $current->lock_version)
                    ->update([
                        'working_deployment_id' => $deployment->id,
                        'lock_version' => $current->lock_version + 1,
                    ]);

                if ($updated !== 1) {
                    throw StaleProjectException::forField('base_version');
                }

                $project->refresh();

                /*
                 * The activity centre advertises a record of the actions that
                 * change a project, and every revision-producing path funnels
                 * through here, so this is the one place that can cover them
                 * all without a second, easily-forgotten call site. It is
                 * written inside the transaction: a revision that lost the
                 * version race must not leave a trace.
                 */
                ActivityEvent::create([
                    'project_id' => $project->id,
                    'actor_id' => $actor?->id,
                    'action' => 'revision',
                    'details' => [
                        'deployment_id' => $deployment->id,
                        'source' => $deployment->source,
                        'file_count' => count($manifest),
                        'total_size' => $totalSize,
                    ],
                ]);

                // Reserve the webhook outbox row before the transaction commits.
                // Queue dispatch happens after commit, so a process crash cannot
                // lose the event between the revision write and the job enqueue.
                app(DeploymentWebhookService::class)->reserve($deployment);

                return $deployment->load('files');
            });
        } catch (\Throwable $exception) {
            // Remove only the prefix this invocation published. A retry that
            // returned an already-ready reservation never sets this flag.
            if ($published && $finalPrefix !== null) {
                app(ContentStore::class)->deletePrefix($finalPrefix);
            }

            throw $exception;
        }

        /*
         * Warn about storage only after the revision is committed, so the
         * percentage reflects what is actually stored. Reading the quota here
         * rather than at the call site covers every revision path at once.
         */
        $owner = $project->user;
        if ($owner instanceof User) {
            app(AccountNotifier::class)->storageNearlyFullFor($owner);
        }

        // Tell a registered pipeline the revision is ready. Queued, so a slow
        // consumer cannot delay the commit that already happened.
        app(DeploymentWebhookService::class)->dispatch($deployment);

        return $deployment;
    }

    /**
     * Local compatibility path used by diagnostics and local-only tooling.
     */
    public function directory(Project $project, Deployment $deployment): string
    {
        if (! ContentDisk::isLocal()) {
            throw new \RuntimeException('Deployment object storage tidak memiliki path lokal.');
        }

        return $this->directoryFor($project->id, $deployment->id);
    }

    /**
     * Stable object-key prefix for one immutable deployment.
     */
    public function prefix(Project $project, Deployment $deployment): string
    {
        return $this->prefixFor($project->id, $deployment->id);
    }

    /**
     * Stable object-key prefix by identifier.
     */
    public function prefixFor(int|string $projectId, int|string $deploymentId): string
    {
        return app(ContentStore::class)->deploymentPrefix($projectId, $deploymentId);
    }

    /**
     * Local compatibility path by identifier.
     */
    public function directoryFor(int|string $projectId, int|string $deploymentId): string
    {
        if (! ContentDisk::isLocal()) {
            throw new \RuntimeException('Deployment object storage tidak memiliki path lokal.');
        }

        return StorageAreas::path(StorageAreas::SITES)."/{$projectId}/{$deploymentId}";
    }
}
