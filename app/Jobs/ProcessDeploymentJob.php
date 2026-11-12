<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\ContentStore;
use App\Services\DeploymentCommitter;
use App\Services\SiteDeploymentService;
use App\Services\StorageQuotaService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Prepares a revision from an uploaded archive off the request thread.
 *
 * The revision row is reserved before the job is queued, so the upload has a
 * visible state the moment the request returns and its space is held against
 * the account quota while the work runs. The uploaded file is moved into
 * private storage first, because the temporary upload path does not survive
 * past the request.
 *
 * A retry that arrives after the work already succeeded is treated as a no-op:
 * the reserved row is the idempotency key.
 */
class ProcessDeploymentJob implements ShouldQueue
{
    use Queueable;

    public const TIMEOUT_SECONDS = 600;

    public int $timeout = self::TIMEOUT_SECONDS;

    /**
     * How long a revision may stay in `processing` before it is considered
     * abandoned and eligible for reaping. A worker that dies mid-run leaves the
     * heartbeat behind, so the age of the heartbeat — not the age of the row —
     * decides.
     */
    public const STALE_AFTER_SECONDS = 1800;

    public function __construct(
        public string $deploymentId,
        public int $actorId,
        public string $storedPath,
        public string $originalName,
        public ?int $expectedVersion = null,
        public ?string $note = null,
        public ?string $idempotencyKey = null,
        public ?string $idempotencyFingerprint = null,
    ) {}

    /**
     * Reserve a revision, park the upload, and return the job that will finish
     * it. The caller decides whether to queue or run it inline.
     */
    public static function dispatchUpload(
        Project $project,
        User $actor,
        UploadedFile $upload,
        ?int $expectedVersion = null,
        ?string $note = null,
        ?string $idempotencyKey = null,
        ?string $idempotencyFingerprint = null,
    ): self {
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

                return new self(
                    deploymentId: $existing->id,
                    actorId: $actor->id,
                    storedPath: '',
                    originalName: $upload->getClientOriginalName(),
                    expectedVersion: $expectedVersion,
                    note: $note,
                    idempotencyKey: $idempotencyKey,
                    idempotencyFingerprint: $idempotencyFingerprint,
                );
            }
        }

        $size = (int) $upload->getSize();
        app(StorageQuotaService::class)->assertCapacity($project->user, $size * 2);

        $deployment = app(SiteDeploymentService::class)->createProcessingDeployment(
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
            return new self(
                deploymentId: $deployment->id,
                actorId: $actor->id,
                storedPath: '',
                originalName: $upload->getClientOriginalName(),
                expectedVersion: $expectedVersion,
                note: $note,
                idempotencyKey: $idempotencyKey,
                idempotencyFingerprint: $idempotencyFingerprint,
            );
        }

        $key = app(ContentStore::class)->incomingPrefix().'/'.Str::ulid().'-'.Str::slug(
            pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME),
        ).'.'.$upload->getClientOriginalExtension();

        try {
            app(ContentStore::class)->writeUpload($key, $upload);
        } catch (Throwable $exception) {
            // The reservation was created before the upload was parked. If the
            // disk rejects the write, release both the quota and any partial
            // object immediately instead of waiting for the reaper.
            try {
                app(SiteDeploymentService::class)->failDeployment(
                    $deployment,
                    'Unggahan antrean tidak dapat diparkir.',
                );
            } catch (Throwable $failure) {
                report($failure);
            }

            try {
                app(ContentStore::class)->deleteKey($key);
            } catch (Throwable $cleanup) {
                report($cleanup);
            }

            throw $exception;
        }

        return new self(
            deploymentId: $deployment->id,
            actorId: $actor->id,
            storedPath: $key,
            originalName: $upload->getClientOriginalName(),
            expectedVersion: $expectedVersion,
            note: $note,
            idempotencyKey: $idempotencyKey,
            idempotencyFingerprint: $idempotencyFingerprint,
        );
    }

    public function handle(SiteDeploymentService $deployments): void
    {
        if ($this->storedPath === '') {
            return;
        }

        $deployment = Deployment::find($this->deploymentId);
        $project = $deployment?->project;
        $store = app(ContentStore::class);

        if (! $deployment instanceof Deployment || ! $project instanceof Project || ! $store->exists($this->storedPath)) {
            $this->discard();

            return;
        }

        // A retry after success must not create a second revision, and a worker
        // that picked up a job whose revision was already committed must not run
        // the extraction twice.
        if ($deployment->isReady()) {
            $this->discard();

            return;
        }

        if ($deployment->isFailed()) {
            $this->discard();

            return;
        }

        if ($this->expectedVersion !== null && $project->lock_version > $this->expectedVersion) {
            $deployments->failDeployment($deployment, 'Revisi lain sudah disimpan lebih dulu.');
            $this->discard();

            return;
        }

        $deployment->forceFill(['heartbeat_at' => now()])->save();

        /*
         * The parked upload is deliberately left in place when this throws: the
         * retry unpacks the same bytes, and discarding them here is what made
         * `$tries` a no-op. `failed()` discards it once the attempts are spent,
         * and maintenance collects it if no worker ever returns.
         */
        $temporary = tempnam(sys_get_temp_dir(), 'luncur-job-');
        if ($temporary === false) {
            throw new \RuntimeException('Unggahan antrean tidak dapat disiapkan.');
        }

        try {
            $store->materializeFile($this->storedPath, $temporary);
            $deployments->prepareReservedDeployment(
                $deployment,
                new UploadedFile($temporary, $this->originalName, null, null, true),
            );
        } finally {
            File::delete($temporary);
        }

        $this->discard();
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Deployment job failed', [
            'deployment' => $this->deploymentId,
            'original_name' => $this->originalName,
            'message' => $exception?->getMessage(),
        ]);

        $deployment = Deployment::find($this->deploymentId);
        if ($deployment instanceof Deployment && $deployment->isProcessing()) {
            app(SiteDeploymentService::class)->failDeployment(
                $deployment,
                $exception?->getMessage() ?: 'Revisi tidak dapat disiapkan.',
            );
        }

        $this->discard();
    }

    /**
     * Abandoned revisions are failed and their reserved space released, so a
     * crashed worker cannot hold a quota hostage or leave a spinner forever.
     *
     * @return int number of revisions reaped
     */
    public static function reapStale(): int
    {
        $cutoff = now()->subSeconds(self::STALE_AFTER_SECONDS);
        $reaped = 0;

        $stale = Deployment::query()
            ->where('status', Deployment::STATUS_PROCESSING)
            ->where(fn ($query) => $query
                ->where('heartbeat_at', '<', $cutoff)
                ->orWhere(fn ($inner) => $inner->whereNull('heartbeat_at')->where('created_at', '<', $cutoff)))
            ->get();

        $deployments = app(SiteDeploymentService::class);

        foreach ($stale as $candidate) {
            $deployment = Deployment::query()->find($candidate->id);
            if (! $deployment instanceof Deployment || ! $deployment->isProcessing()) {
                continue;
            }

            // Claim the state before touching content. A worker that wins the
            // race will either finish first or be rejected by the committer's
            // terminal-state check; it can never resurrect this revision.
            if (! $deployments->failDeployment($deployment, 'Revisi dihentikan karena melewati batas waktu.')) {
                continue;
            }

            $project = $deployment->project;
            if ($project instanceof Project) {
                app(ContentStore::class)->deletePrefix(
                    app(DeploymentCommitter::class)->prefix($project, $deployment),
                );
            }

            $reaped++;
        }

        return $reaped;
    }

    private function discard(): void
    {
        app(ContentStore::class)->deleteKey($this->storedPath);
    }
}
