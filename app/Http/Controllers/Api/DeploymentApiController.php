<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessDeploymentJob;
use App\Models\ApiToken;
use App\Models\Deployment;
use App\Models\Operation;
use App\Models\Project;
use App\Services\ProjectAccessService;
use App\Services\ProjectReleaseService;
use App\Services\SiteDeploymentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Scoped JSON API for CI pipelines.
 *
 * This is a separate contract from the Inertia dashboard: it always returns
 * JSON, never a redirect, and it requires a bearer token with an explicit
 * scope. Deploying and publishing are separate operations so a pipeline cannot
 * accidentally push work live.
 */
class DeploymentApiController extends Controller
{
    public function __construct(
        private SiteDeploymentService $deployments,
        private ProjectReleaseService $releases,
        private ProjectAccessService $access,
    ) {}

    public function deploy(Request $request, string $project): JsonResponse
    {
        $model = $this->authorize($request, $project, ApiToken::SCOPE_DEPLOY);

        $validated = $request->validate([
            'upload' => ['required', 'file', 'extensions:html,htm,zip', 'mimes:html,htm,zip,txt',
                'max:'.(int) (SiteDeploymentService::MAX_UPLOAD_BYTES / 1024)],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
            'base_version' => ['nullable', 'integer', 'min:0'],
        ]);

        $key = $validated['idempotency_key'] ?? null;
        $fingerprint = $this->uploadFingerprint($request);

        if ($key !== null) {
            $existing = $this->replay($request->user()->id, $model->id, $key, 'deploy', $fingerprint);
            if ($existing !== null) {
                return response()->json($existing, 200);
            }

            $existingDeployment = $model->deployments()
                ->where('actor_id', $request->user()->id)
                ->where('idempotency_key', $key)
                ->first();

            if ($existingDeployment instanceof Deployment) {
                if ($existingDeployment->idempotency_fingerprint !== $fingerprint) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Kunci ini sudah dipakai untuk berkas yang berbeda.',
                    ]);
                }

                return response()->json($this->deploymentPayload($existingDeployment), $existingDeployment->isProcessing() ? 202 : 200);
            }
        }

        if (config('luncur.queue_deployments')) {
            $job = ProcessDeploymentJob::dispatchUpload(
                project: $model,
                actor: $request->user(),
                upload: $request->file('upload'),
                expectedVersion: $validated['base_version'] ?? null,
                note: $validated['note'] ?? null,
                idempotencyKey: $key,
                idempotencyFingerprint: $fingerprint,
            );
            dispatch($job);
            $deployment = Deployment::query()->findOrFail($job->deploymentId);
        } else {
            try {
                $deployment = $this->deployments->deployUpload(
                    project: $model,
                    actor: $request->user(),
                    upload: $request->file('upload'),
                    expectedVersion: $validated['base_version'] ?? null,
                    note: $validated['note'] ?? null,
                    idempotencyKey: $key,
                    idempotencyFingerprint: $fingerprint,
                );
            } catch (\Throwable $exception) {
                /*
                 * A failed operation is recorded too, so a pipeline that
                 * retries can tell "this key never produced a revision" from
                 * "this key produced a revision that has since been deleted".
                 * Without the row, the retry looks like a brand-new request and
                 * a second attempt is made against bytes that already failed.
                 */
                $this->recordFailure($request->user()->id, $model->id, $key, 'deploy', $fingerprint, $exception);

                throw $exception;
            }
        }

        $payload = $this->deploymentPayload($deployment);

        if ($key !== null) {
            $stored = $this->record($request->user()->id, $key, 'deploy', $fingerprint, $payload, $model->id);

            if ($stored !== null) {
                return response()->json($stored, 200);
            }
        }

        return response()->json($payload, $deployment->isProcessing() ? 202 : 201);
    }

    /** @return array{deployment_id: string, file_count: int, total_size: int, status: string} */
    private function deploymentPayload(Deployment $deployment): array
    {
        return [
            'deployment_id' => $deployment->id,
            'file_count' => $deployment->file_count,
            'total_size' => $deployment->total_size,
            'status' => $deployment->status,
        ];
    }

    public function publish(Request $request, string $project): JsonResponse
    {
        $model = $this->authorize($request, $project, ApiToken::SCOPE_PUBLISH);

        // Suspension stops publication for the same reason it does on the
        // dashboard (ProjectPolicy::publish): the site is taken down until it
        // is resumed. Uploads and reads keep working, so the owner can still
        // prepare the fix that gets it published again.
        abort_if($model->isSuspended(), 403, 'Website ini sedang ditangguhkan, jadi rilis tidak dapat dipublikasikan.');

        $validated = $request->validate([
            'deployment_id' => ['nullable', 'string', 'ulid'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'base_version' => ['nullable', 'integer', 'min:0'],
            'configuration' => ['nullable', 'array'],
            'configuration.routing' => ['nullable', 'string', 'in:static,spa'],
            'configuration.not_found' => ['nullable', 'string', 'max:512'],
            'configuration.redirects' => ['sometimes', 'array', 'list', 'max:50'],
        ]);

        $key = $validated['idempotency_key'] ?? null;
        $fingerprint = hash('sha256', json_encode($validated, JSON_THROW_ON_ERROR));

        if ($key !== null) {
            $existing = $this->replay($request->user()->id, $model->id, $key, 'publish', $fingerprint);
            if ($existing !== null) {
                return response()->json($existing, 200);
            }
        }

        $deploymentId = $validated['deployment_id'] ?? $model->working_deployment_id;
        $deployment = $deploymentId === null ? null : $model->deployments()->find($deploymentId);

        if (! $deployment instanceof Deployment) {
            throw ValidationException::withMessages(['deployment_id' => 'Deployment tidak ditemukan pada proyek ini.']);
        }

        /** @var array{routing?: string|null, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>} $configuration */
        $configuration = $validated['configuration'] ?? [];
        $current = $model->servingConfiguration();

        $release = $this->releases->publish(
            project: $model,
            actor: $request->user(),
            deployment: $deployment,
            configuration: [
                'routing' => $configuration['routing'] ?? $current['routing'],
                'not_found' => array_key_exists('not_found', $configuration)
                    ? $configuration['not_found']
                    : $this->inheritedNotFoundDocument($current['not_found'], $deployment),
                'redirects' => $configuration['redirects'] ?? $current['redirects'],
            ],
            expectedVersion: $validated['base_version'] ?? null,
        );

        $payload = [
            'release_id' => $release->id,
            'deployment_id' => $release->deployment_id,
            'public_url' => $model->publicUrl(),
            'status' => 'published',
        ];

        if ($key !== null) {
            $stored = $this->record($request->user()->id, $key, 'publish', $fingerprint, $payload, $model->id);

            if ($stored !== null) {
                return response()->json($stored, 200);
            }
        }

        return response()->json($payload, 200);
    }

    public function deploymentStatus(Request $request, string $project, string $deployment): JsonResponse
    {
        $model = $this->authorize($request, $project, ApiToken::SCOPE_DEPLOY);
        $revision = $model->deployments()->find($deployment);
        abort_unless($revision instanceof Deployment, 404);

        return response()->json([
            'deployment_id' => $revision->id,
            'status' => $revision->status,
            'failure_reason' => $revision->failure_reason,
            'file_count' => $revision->file_count,
            'total_size' => $revision->total_size,
            'reserved_size' => $revision->reserved_size,
            'heartbeat_at' => $revision->heartbeat_at?->toIso8601String(),
        ]);
    }

    public function show(Request $request, string $project): JsonResponse
    {
        $model = $this->authorize($request, $project, ApiToken::SCOPE_READ);

        return response()->json([
            'project' => [
                'id' => $model->id,
                'name' => $model->name,
                'slug' => $model->slug,
                'lock_version' => $model->lock_version,
                'is_published' => $model->isPublished(),
                'working_deployment_id' => $model->working_deployment_id,
                'published_release_id' => $model->published_release_id,
                'public_url' => $model->publicUrl(),
            ],
        ]);
    }

    private function authorize(Request $request, string $project, string $scope): Project
    {
        $token = $request->attributes->get('api_token');
        abort_unless($token instanceof ApiToken, 401);
        abort_unless($token->allows($scope), 403);

        $model = Project::query()->whereKey($project)->first();
        abort_unless($model instanceof Project, 404);
        abort_unless($model->user_id === $request->user()->id, 403);
        abort_unless($token->coversProject($model), 403);

        $this->access->touchToken($token);

        return $model;
    }

    /**
     * Identify the uploaded archive by its contents.
     *
     * The client filename is not part of the identity: the same bytes sent
     * again under the same key is the same request whatever the file is
     * called, and a *changed* archive under the same key is refused as a
     * collision. The name must not be hashed in — a pipeline that renamed its
     * artifact between attempts would otherwise be told its own replay was a
     * different request. The name alone would be wrong in the other direction:
     * a re-run with the same key and a changed archive of the same name would
     * be served the previous deployment, reporting success for bytes that were
     * never stored.
     */
    private function uploadFingerprint(Request $request): string
    {
        $path = $request->file('upload')?->getRealPath();

        return is_string($path) && is_file($path) ? (string) hash_file('sha256', $path) : '';
    }

    /**
     * Carry the current 404 document over only if the target revision has it.
     *
     * An inherited path is not a client instruction, so a revision that happens
     * to drop that file should not make publishing fail; it just stops being
     * the 404 document. Same rule as the dashboard's PublishReleaseRequest.
     */
    private function inheritedNotFoundDocument(?string $document, Deployment $deployment): ?string
    {
        if ($document === null) {
            return null;
        }

        return $deployment->files()->where('path', $document)->exists() ? $document : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function replay(int $actorId, string $projectId, string $key, string $action, string $fingerprint): ?array
    {
        $operation = Operation::query()
            ->where('actor_id', $actorId)
            ->where('project_id', $projectId)
            ->where('idempotency_key', $key)
            ->first();

        if ($operation === null) {
            return null;
        }

        if ($operation->action !== $action || $operation->fingerprint !== $fingerprint) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Kunci ini sudah dipakai untuk permintaan yang berbeda.',
            ]);
        }

        /*
         * A failed attempt is terminal for its key. Replaying the failure as a
         * success would report a 200 for work that never happened; silently
         * retrying would make the key non-idempotent. The client is told the
         * key belongs to a failed attempt so it can decide to use a new one.
         */
        if ($operation->status === Operation::STATUS_FAILED) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Kunci ini sudah dipakai oleh permintaan yang gagal. Gunakan kunci baru untuk mencoba lagi.',
            ]);
        }

        return $operation->result;
    }

    /**
     * Record the idempotency ledger row for a completed operation.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null the stored result when a concurrent
     *                                   request already recorded this key
     */
    private function record(int $actorId, string $key, string $action, string $fingerprint, array $payload, string $projectId): ?array
    {
        try {
            Operation::create([
                'project_id' => $projectId,
                'actor_id' => $actorId,
                'idempotency_key' => $key,
                'action' => $action,
                'fingerprint' => $fingerprint,
                'status' => Operation::STATUS_SUCCEEDED,
                'result' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two requests can pass the replay check together; the unique index
            // on (project_id, actor_id, idempotency_key) then refuses the
            // loser's row. The stored row is this key's answer, so answer with
            // it: the caller receives the replay it would have got had it
            // arrived a moment later, never a 500 for a repeated key.
            return $this->replay($actorId, $projectId, $key, $action, $fingerprint);
        }

        return null;
    }

    /**
     * Record a failed operation so a retry under the same key is not mistaken
     * for a first attempt.
     *
     * The row is best-effort: a failure to write the ledger must not replace
     * the original exception the caller is about to see.
     */
    private function recordFailure(int $actorId, string $projectId, ?string $key, string $action, string $fingerprint, \Throwable $exception): void
    {
        if ($key === null) {
            return;
        }

        try {
            Operation::create([
                'project_id' => $projectId,
                'actor_id' => $actorId,
                'idempotency_key' => $key,
                'action' => $action,
                'fingerprint' => $fingerprint,
                'status' => Operation::STATUS_FAILED,
                'result' => [
                    'error' => $exception instanceof ValidationException ? 'validation' : 'failed',
                    'message' => mb_substr($exception->getMessage(), 0, 500),
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request already recorded this key; nothing to add.
        }
    }
}
