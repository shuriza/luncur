<?php

namespace App\Services;

use App\Exceptions\StaleProjectException;
use App\Models\Deployment;
use App\Models\DeploymentFile;
use App\Models\Project;
use App\Models\User;
use App\Notifications\AccountNotifier;
use App\Support\DeploymentRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The revision workflow: upload, edit, mutate files, restore, export.
 *
 * This class is the public surface the rest of the application depends on. The
 * work itself lives in four collaborators, because each answers a different
 * question and each is unsafe on its own:
 *
 *  - {@see DeploymentArchiveService} reads untrusted input (paths, symlinks,
 *    sizes) and produces a safe file set;
 *  - {@see DeploymentFilePlanner} validates a whole file mutation before any of
 *    it is written, so a batch is atomic;
 *  - {@see DeploymentCommitter} turns a prepared directory into an immutable
 *    revision, holding the version check, the storage ceiling, and the
 *    single-owner directory move;
 *  - this class sequences them and owns the flows that combine them.
 *
 * The limits are constants here for compatibility with existing call sites and
 * validation rules; the values themselves live in {@see DeploymentRules}, so
 * the number enforced during extraction and the number in a form request cannot
 * drift apart.
 */
class SiteDeploymentService
{
    public const MAX_UPLOAD_BYTES = DeploymentRules::MAX_UPLOAD_BYTES;

    public const MAX_EXTRACTED_BYTES = DeploymentRules::MAX_EXTRACTED_BYTES;

    public const MAX_FILES = DeploymentRules::MAX_FILES;

    public const MAX_EDIT_BYTES = DeploymentRules::MAX_EDIT_BYTES;

    /** @var array<string, string> */
    public const MIME_TYPES = DeploymentRules::MIME_TYPES;

    public function __construct(
        private DeploymentArchiveService $archives,
        private DeploymentFilePlanner $planner,
        private DeploymentCommitter $committer,
        private DeploymentSnapshotService $snapshots,
        private DeploymentAssetService $assets,
    ) {}

    public function deployUpload(
        Project $project,
        User $actor,
        UploadedFile $upload,
        ?int $expectedVersion = null,
        ?string $note = null,
        ?string $idempotencyKey = null,
        ?string $idempotencyFingerprint = null,
    ): Deployment {
        if ($idempotencyKey !== null) {
            $existing = $project->deployments()
                ->where('actor_id', $actor->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing instanceof Deployment) {
                if ($existing->idempotency_fingerprint !== $idempotencyFingerprint) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Kunci ini sudah dipakai untuk berkas yang berbeda.',
                    ]);
                }

                return $existing;
            }
        }

        if ($upload->getSize() > DeploymentRules::MAX_UPLOAD_BYTES) {
            throw ValidationException::withMessages(['upload' => 'Ukuran upload maksimal 15 MB.']);
        }

        // Every revision is kept, so the account limit is checked against the
        // whole store rather than only the active snapshot.
        $size = (int) $upload->getSize();
        app(StorageQuotaService::class)->assertCapacity($project->user, $size * 2);

        $deployment = $this->createProcessingDeployment(
            project: $project,
            actor: $actor,
            source: 'upload',
            originalName: $upload->getClientOriginalName(),
            expectedVersion: $expectedVersion,
            note: $note,
            reservedSize: $size * 2,
            idempotencyKey: $idempotencyKey,
            idempotencyFingerprint: $idempotencyFingerprint,
        );

        if ($idempotencyKey !== null && ! $deployment->wasRecentlyCreated) {
            return $deployment;
        }

        return $this->prepareReservedDeployment($deployment, $upload, $project);
    }

    /**
     * Reserve a revision row before its files exist.
     *
     * The row is visible immediately, which is what lets a queued upload report
     * progress and lets a failure explain itself instead of vanishing. The space
     * a job holds is recorded as `reserved_size`, so two concurrent uploads
     * cannot both spend the same allowance.
     */
    public function createProcessingDeployment(
        Project $project,
        User $actor,
        string $source,
        ?string $originalName,
        ?int $expectedVersion,
        ?string $note,
        int $reservedSize,
        ?string $idempotencyKey = null,
        ?string $idempotencyFingerprint = null,
    ): Deployment {
        return DB::transaction(function () use (
            $project,
            $actor,
            $source,
            $originalName,
            $expectedVersion,
            $note,
            $reservedSize,
            $idempotencyKey,
            $idempotencyFingerprint,
        ): Deployment {
            $current = Project::whereKey($project->id)->lockForUpdate()->first();
            if (! $current instanceof Project) {
                abort(404);
            }
            $owner = User::whereKey($current->user_id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey !== null) {
                $existing = Deployment::query()
                    ->where('project_id', $current->id)
                    ->where('actor_id', $actor->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof Deployment) {
                    if ($existing->idempotency_fingerprint !== $idempotencyFingerprint) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'Kunci ini sudah dipakai untuk berkas yang berbeda.',
                        ]);
                    }

                    return $existing;
                }
            }

            app(StorageQuotaService::class)->assertCapacity($owner, $reservedSize);
            if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
                throw StaleProjectException::forField('base_version');
            }

            return $project->deployments()->create([
                'actor_id' => $actor->id,
                'source' => $source,
                'original_name' => $originalName,
                'idempotency_key' => $idempotencyKey,
                'idempotency_fingerprint' => $idempotencyFingerprint,
                'file_count' => 0,
                'total_size' => 0,
                'reserved_size' => $reservedSize,
                'status' => Deployment::STATUS_PROCESSING,
                'heartbeat_at' => now(),
                'note' => $note,
                'published_at' => now(),
            ]);
        });
    }

    /**
     * Unpack a stored upload into a reserved revision and commit it.
     *
     * A failure is recorded on the revision itself before the exception travels
     * on, so the reason survives the request that triggered it.
     */
    public function prepareReservedDeployment(
        Deployment $deployment,
        UploadedFile $upload,
        ?Project $project = null,
    ): Deployment {
        // The caller's project instance is refreshed by the commit, so pass it
        // through instead of loading a second instance that nobody holds.
        $project ??= $deployment->project;
        if (! $project instanceof Project) {
            abort(404);
        }

        $staging = $this->archives->makeStagingDirectory();

        try {
            $extension = strtolower($upload->getClientOriginalExtension());

            if (in_array($extension, ['html', 'htm'], true)) {
                if (! File::copy($upload->getRealPath(), $staging.DIRECTORY_SEPARATOR.'index.html')) {
                    throw ValidationException::withMessages(['upload' => 'File HTML tidak dapat disimpan.']);
                }
            } elseif ($extension === 'zip') {
                $this->archives->extractZip($upload->getRealPath(), $staging);
            } else {
                throw ValidationException::withMessages([
                    'upload' => 'Gunakan file HTML, HTM, atau ZIP.',
                ]);
            }

            return $this->committer->commitStaging($deployment, $project, $staging);
        } catch (\Throwable $exception) {
            $this->failDeployment($deployment, $this->failureReason($exception));

            throw $exception;
        } finally {
            /*
             * The commit consumes the staging directory by moving it, so this
             * only fires when the work was abandoned: a rejected archive, or a
             * duplicate attempt that found the revision already committed and
             * returned the existing one. Without it, each of those left a full
             * copy of the site behind.
             */
            if (File::isDirectory($staging)) {
                File::deleteDirectory($staging);
            }
        }
    }

    /**
     * Mark a revision as failed and release the space it reserved.
     */
    public function failDeployment(Deployment $deployment, string $reason): bool
    {
        $updated = DB::transaction(function () use ($deployment, $reason): int {
            $updated = Deployment::query()
                ->whereKey($deployment->id)
                ->where('status', Deployment::STATUS_PROCESSING)
                ->update([
                    'status' => Deployment::STATUS_FAILED,
                    'failure_reason' => Str::limit($reason, 500, ''),
                    'reserved_size' => 0,
                    'heartbeat_at' => null,
                    'updated_at' => now(),
                ]);

            if ($updated === 1) {
                $deployment->refresh();

                try {
                    app(DeploymentWebhookService::class)->reserve($deployment);
                } catch (\Throwable $exception) {
                    // Failure reporting must not turn a failed deployment back
                    // into an unhandled worker exception.
                    report($exception);
                }
            }

            return $updated;
        });

        if ($updated !== 1) {
            return false;
        }

        $deployment->refresh();

        // Every failed revision funnels through here, so this is the single
        // place that can tell the owner their upload did not make it.
        app(AccountNotifier::class)->deploymentFailed($deployment, $reason);
        app(DeploymentWebhookService::class)->dispatch($deployment);

        return true;
    }

    /**
     * A validation failure carries its explanation in the error bag, not in the
     * exception message, so unwrap it before storing.
     */
    private function failureReason(\Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            $messages = array_merge(...array_values($exception->errors()));

            if ($messages !== []) {
                return (string) reset($messages);
            }
        }

        return $exception->getMessage() !== '' ? $exception->getMessage() : 'Revisi tidak dapat disiapkan.';
    }

    public function deployEdit(
        Project $project,
        Deployment $base,
        User $actor,
        DeploymentFile $file,
        string $content,
        ?int $expectedVersion = null,
    ): Deployment {
        if ($base->project_id !== $project->id || $file->deployment_id !== $base->id || ! $file->editable) {
            abort(404);
        }

        if (strlen($content) > DeploymentRules::MAX_EDIT_BYTES) {
            throw ValidationException::withMessages([
                'content' => 'Ukuran file hasil edit maksimal 2 MB.',
            ]);
        }

        if (! DeploymentRules::isText($content)) {
            throw ValidationException::withMessages(['content' => 'Editor hanya mendukung teks UTF-8, bukan file biner.']);
        }

        $source = $this->committer->prefix($project, $base);
        $staging = $this->archives->makeStagingDirectory();

        try {
            if (! app(ContentStore::class)->materializePrefix($source, $staging)) {
                throw ValidationException::withMessages([
                    'content' => 'Revisi tidak dapat disiapkan. Coba lagi.',
                ]);
            }

            $target = $this->archives->safeAbsolutePath($staging, $file->path);
            File::ensureDirectoryExists(dirname($target));
            if (File::put($target, $content) !== strlen($content)) {
                throw ValidationException::withMessages(['content' => 'Perubahan tidak dapat disimpan.']);
            }

            return $this->committer->publishDirectory(
                project: $project,
                actor: $actor,
                staging: $staging,
                source: 'editor',
                originalName: $file->path,
                expectedVersion: $expectedVersion,
            );
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);

            throw $exception;
        }
    }

    public function manageFile(
        Project $project, User $actor, ?int $expectedVersion, string $operation,
        ?DeploymentFile $file = null, ?string $path = null, string $content = '',
    ): Deployment {
        abort_unless(in_array($operation, ['create', 'rename', 'delete'], true), 404);
        abort_unless($operation === 'create' || ($file instanceof DeploymentFile), 404);

        $operations = [[
            'type' => $operation,
            'path' => $file === null ? ($path ?? '') : $file->path,
            'target' => $path,
            'content' => $content,
        ]];

        return $this->applyOperations($project, $actor, $expectedVersion, $operations, 'editor', $file);
    }

    /**
     * Apply several file operations as one immutable revision. Every operation
     * is validated against the resulting file set before anything is written,
     * so a single bad entry cannot leave a half-applied revision behind.
     *
     * @param  list<array{type: string, path: string, target?: string|null, content?: string|null}>  $operations
     */
    public function manageFiles(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $operations,
    ): Deployment {
        if ($operations === []) {
            throw ValidationException::withMessages(['operations' => 'Tidak ada operasi file yang dikirim.']);
        }

        return $this->applyOperations(
            $project,
            $actor,
            $expectedVersion,
            $operations,
            'editor',
            errorField: 'operations',
        );
    }

    /**
     * Save edited content for several existing files as one revision.
     *
     * @param  array<string, string>  $contents  path => new content
     */
    public function editFiles(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $contents,
    ): Deployment {
        $operations = [];
        foreach ($contents as $path => $content) {
            $operations[] = [
                'type' => 'edit',
                'path' => (string) $path,
                'target' => (string) $path,
                'content' => $content,
            ];
        }

        if ($operations === []) {
            throw ValidationException::withMessages(['files' => 'Tidak ada perubahan yang dikirim.']);
        }

        return $this->applyOperations(
            $project,
            $actor,
            $expectedVersion,
            $operations,
            'editor',
            errorField: 'files',
        );
    }

    /**
     * Add or replace binary assets as one revision.
     *
     * @param  array<string, string>  $contents  path => raw bytes
     */
    public function addBinaryFiles(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $contents,
    ): Deployment {
        return $this->assets->add($project, $actor, $expectedVersion, $contents);
    }

    /**
     * @param  list<array{type: string, path: string, target?: string|null, content?: string|null}>  $operations
     */
    private function applyOperations(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $operations,
        string $source,
        ?DeploymentFile $file = null,
        string $errorField = 'path',
    ): Deployment {
        $project->refresh();
        if ($expectedVersion !== null && $project->lock_version !== $expectedVersion) {
            throw StaleProjectException::forField('base_version');
        }

        $base = $project->workingDeployment;
        abort_unless($base instanceof Deployment, 404);

        // A file ID from another revision or another project is not actionable.
        // Checked after the version so an outdated client is told to reload
        // rather than being shown a confusing 404.
        if ($file !== null) {
            abort_unless($file->deployment_id === $base->id, 404);
        }

        try {
            $planned = $this->planner->plan($base, $operations);

            $staging = $this->archives->makeStagingDirectory();

            try {
                if (! app(ContentStore::class)->materializePrefix(
                    $this->committer->prefix($project, $base),
                    $staging,
                )) {
                    throw ValidationException::withMessages(['path' => 'Revisi tidak dapat disiapkan.']);
                }

                $this->planner->apply($staging, $planned);

                return $this->committer->publishDirectory(
                    project: $project,
                    actor: $actor,
                    staging: $staging,
                    source: $source,
                    originalName: $planned[0]['target'],
                    expectedVersion: $expectedVersion,
                );
            } catch (\Throwable $exception) {
                File::deleteDirectory($staging);
                throw $exception;
            }
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->planner->remapErrors($exception->errors(), $errorField));
        }
    }

    public function deleteProjectFiles(Project $project): void
    {
        app(ContentStore::class)->deletePrefix(
            app(ContentStore::class)->projectPrefix($project->id),
        );
    }

    /** The caller must delete the archive after sending it. */
    public function exportArchive(Project $project, Deployment $deployment): string
    {
        return $this->snapshots->exportArchive($project, $deployment);
    }

    public function directory(Project $project, Deployment $deployment): string
    {
        return $this->committer->directory($project, $deployment);
    }

    /**
     * Copy an existing deployment into a brand new immutable snapshot.
     *
     * With `$paths === null` the whole snapshot is copied. Otherwise only the
     * listed paths are taken from the source and merged over the current
     * working copy, so restoring one file never discards other work.
     *
     * @param  list<string>|null  $paths
     */
    public function snapshotDeployment(
        Project $project,
        User $actor,
        Deployment $source,
        ?array $paths,
        ?int $expectedVersion,
        ?string $note = null,
        string $sourceLabel = 'restore',
        bool $allowForeignSource = false,
    ): Deployment {
        return $this->snapshots->snapshot(
            project: $project,
            actor: $actor,
            source: $source,
            paths: $paths,
            expectedVersion: $expectedVersion,
            note: $note,
            sourceLabel: $sourceLabel,
            allowForeignSource: $allowForeignSource,
        );
    }

    /**
     * Publish an already-prepared staging directory.
     *
     * Used by flows that build the file set themselves (backup import) instead
     * of starting from an existing deployment.
     */
    public function publishStagedSnapshot(
        Project $project,
        User $actor,
        string $staging,
        string $source,
        ?string $originalName,
        ?string $note = null,
    ): Deployment {
        return $this->committer->publishDirectory(
            project: $project,
            actor: $actor,
            staging: $staging,
            source: $source,
            originalName: $originalName,
            note: $note,
        );
    }
}
