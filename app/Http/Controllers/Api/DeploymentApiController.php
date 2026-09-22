<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Deployment;
use App\Models\Operation;
use App\Models\Project;
use App\Services\ProjectAccessService;
use App\Services\ProjectReleaseService;
use App\Services\SiteDeploymentService;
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
        }

        $deployment = $this->deployments->deployUpload(
            project: $model,
            actor: $request->user(),
            upload: $request->file('upload'),
            expectedVersion: $validated['base_version'] ?? null,
            note: $validated['note'] ?? null,
        );

        $payload = [
            'deployment_id' => $deployment->id,
            'file_count' => $deployment->file_count,
            'total_size' => $deployment->total_size,
            'status' => 'ready',
        ];

        if ($key !== null) {
            $this->record($request->user()->id, $key, 'deploy', $fingerprint, $payload, $model->id);
        }

        return response()->json($payload, 201);
    }

    public function publish(Request $request, string $project): JsonResponse
    {
        $model = $this->authorize($request, $project, ApiToken::SCOPE_PUBLISH);

        $validated = $request->validate([
            'deployment_id' => ['nullable', 'string', 'ulid'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'base_version' => ['nullable', 'integer', 'min:0'],
            'configuration' => ['nullable', 'array'],
            'configuration.routing' => ['nullable', 'string', 'in:static,spa'],
            'configuration.not_found' => ['nullable', 'string', 'max:512'],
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

        $release = $this->releases->publish(
            project: $model,
            actor: $request->user(),
            deployment: $deployment,
            configuration: [
                'routing' => $validated['configuration']['routing'] ?? $model->servingConfiguration()['routing'],
                'not_found' => array_key_exists('not_found', $validated['configuration'] ?? [])
                    ? $validated['configuration']['not_found']
                    : null,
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
            $this->record($request->user()->id, $key, 'publish', $fingerprint, $payload, $model->id);
        }

        return response()->json($payload, 200);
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
     * Identify the uploaded archive by its contents, not its name.
     *
     * The name alone is not enough: a pipeline that re-runs with the same
     * idempotency key and a *changed* archive of the same name would be served
     * the previous deployment as a replay, and the pipeline would report
     * success for bytes that were never stored.
     */
    private function uploadFingerprint(Request $request): string
    {
        $upload = $request->file('upload');
        $path = $upload?->getRealPath();

        return hash('sha256', implode("\0", [
            (string) $upload?->getClientOriginalName(),
            is_string($path) && is_file($path) ? (string) hash_file('sha256', $path) : '',
        ]));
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

        return $operation->result;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(int $actorId, string $key, string $action, string $fingerprint, array $payload, string $projectId): void
    {
        Operation::create([
            'project_id' => $projectId,
            'actor_id' => $actorId,
            'idempotency_key' => $key,
            'action' => $action,
            'fingerprint' => $fingerprint,
            'status' => Operation::STATUS_SUCCEEDED,
            'result' => $payload,
        ]);
    }
}
