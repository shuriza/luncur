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
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Turns a prepared staging directory into an immutable revision.
 *
 * Every path that produces a revision funnels through here — upload, editor,
 * asset, restore, backup import — so this is the one place that can guarantee
 * the invariants that must hold for all of them: the version check, the account
 * storage ceiling, the atomic directory move, and the activity record.
 *
 * The move is the dangerous part. Staging is moved onto the final directory,
 * and the failure handler removes the final directory — so the handler must
 * only ever remove a directory this invocation created. A retry that arrives
 * after the winner has committed must return the winner's revision, not delete
 * its files.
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
        $finalDirectory = null;
        $moved = false;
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
                &$finalDirectory,
                &$moved,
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

                $finalDirectory = $this->directory($project, $deployment);
                File::ensureDirectoryExists(dirname($finalDirectory));

                // Never move onto a directory that already holds this
                // revision's files: `moveDirectory` would fail, and the failure
                // path below would then remove content this invocation did not
                // create.
                if (File::isDirectory($finalDirectory) && File::allFiles($finalDirectory) !== []) {
                    throw ValidationException::withMessages([
                        'upload' => 'Revisi ini sudah memiliki berkas. Muat ulang halaman sebelum mencoba lagi.',
                    ]);
                }

                if (! File::moveDirectory($staging, $finalDirectory)) {
                    throw ValidationException::withMessages(['upload' => 'Deployment tidak dapat dipublikasikan.']);
                }

                $moved = true;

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

                return $deployment->load('files');
            });
        } catch (\Throwable $exception) {
            // Only remove what this invocation put there. Deleting on any
            // failure is what turned a rejected retry into data loss.
            if ($moved && $finalDirectory !== null) {
                File::deleteDirectory($finalDirectory);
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

    public function directory(Project $project, Deployment $deployment): string
    {
        return $this->directoryFor($project->id, $deployment->id);
    }

    /**
     * The same layout by identifier, for callers that hold ids rather than
     * models. Both forms resolve through one place, so the layout of the store
     * has exactly one definition.
     */
    public function directoryFor(int|string $projectId, int|string $deploymentId): string
    {
        return StorageAreas::path(StorageAreas::SITES)."/{$projectId}/{$deploymentId}";
    }
}
