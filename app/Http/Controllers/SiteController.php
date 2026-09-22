<?php

namespace App\Http\Controllers;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use App\Services\ProjectAccessService;
use App\Services\SiteResponseService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SiteController extends Controller
{
    public function __construct(
        private SiteResponseService $sites,
        private ProjectAccessService $access,
    ) {}

    public function public(Request $request, string $project, ?string $path = null): Response|BinaryFileResponse
    {
        $custom = $this->access->resolveHost($request->getHost());
        if ($custom instanceof Project) {
            return $this->servePublished($custom, $path);
        }

        $model = $this->sites->resolveBySlug($project);
        abort_unless($model instanceof Project && $model->isPubliclyServable(), 404);

        return $this->servePublished($model, $path);
    }

    /**
     * Read-only access to a pinned deployment through a revocable share link.
     */
    public function share(string $token, ?string $path = null): Response|BinaryFileResponse
    {
        // Only a request for the page itself is a visit; the assets it pulls in
        // are part of the same view.
        $isDocument = $this->sites->isDocumentRequest($path);

        $resolved = $this->access->resolveShare($token, $isDocument);
        abort_unless($resolved !== null, 404);

        $project = $resolved['project'];
        $deployment = $resolved['share']->deployment;

        return $this->sites->response(
            project: $project,
            deployment: $deployment,
            requestedPath: $path,
            configuration: $project->servingConfiguration(),
            assetPrefix: '/sh/'.$token.'/',
        );
    }

    /**
     * Immutable per-revision asset URL.
     *
     * Only deployments that belong to a published release, or are the current
     * working copy of their owner, are reachable. A guessed deployment ID for
     * someone else's private work returns 404.
     */
    public function versioned(Request $request, Project $project, Deployment $deployment, ?string $path = null): Response|BinaryFileResponse
    {
        abort_unless($deployment->project_id === $project->id, 404);

        $published = $project->isPubliclyServable()
            && $project->releases()->where('deployment_id', $deployment->id)->exists();

        $isOwner = $request->user() !== null && $project->isOwnedBy($request->user());

        abort_unless($published || $isOwner, 404);

        return $this->sites->response(
            project: $project,
            deployment: $deployment,
            requestedPath: $path,
            configuration: $project->servingConfiguration(),
            assetPrefix: '/v/'.rawurlencode($project->id).'/'.$deployment->id.'/',
        );
    }

    private function servePublished(Project $project, ?string $path): Response|BinaryFileResponse
    {
        $release = $project->publishedRelease;
        abort_unless($release instanceof Release, 404);

        return $this->sites->response(
            project: $project,
            deployment: $release->deployment,
            requestedPath: $path,
            configuration: [
                'routing' => $release->routing(),
                'not_found' => $release->notFoundDocument(),
            ],
            assetPrefix: $this->assetPrefix($project, $release->deployment_id),
        );
    }

    /**
     * Absolute asset prefix for published content.
     *
     * Root-relative assets are rewritten to a per-revision URL. When content is
     * served from its own origin, that URL must be absolute, because the
     * document and its assets no longer share an origin.
     */
    private function assetPrefix(Project $project, string $deploymentId): string
    {
        $path = '/v/'.rawurlencode($project->id).'/'.$deploymentId.'/';
        $origin = (string) config('luncur.content_origin', '');

        return $origin !== '' ? rtrim($origin, '/').$path : $path;
    }

    /**
     * Owner-only preview of the working copy. Drafts stay private.
     */
    public function preview(Project $project, ?string $path = null): RedirectResponse
    {
        Gate::authorize('view', $project);
        abort_unless($project->working_deployment_id !== null, 404);

        return redirect('/p/'.$this->token($project, $project->working_deployment_id).'/'.ltrim($path ?? '', '/'));
    }

    /**
     * Owner-only preview of a historical deployment. Does not change pointers.
     */
    public function historical(Project $project, Deployment $deployment, ?string $path = null): RedirectResponse
    {
        Gate::authorize('view', $project);
        abort_unless($deployment->project_id === $project->id, 404);

        return redirect('/p/'.$this->token($project, $deployment->id).'/'.ltrim($path ?? '', '/'));
    }

    public function capability(string $token, ?string $path = null): Response|BinaryFileResponse
    {
        $payload = $this->payload($token);
        $project = Project::withTrashed()->find($payload['project']);
        abort_unless($project instanceof Project, 404);

        $deployment = $project->deployments()->find($payload['deployment']);
        abort_unless($deployment instanceof Deployment, 404);

        $configuration = $project->servingConfiguration();

        return $this->sites->response(
            project: $project,
            deployment: $deployment,
            requestedPath: $path,
            configuration: $configuration,
            assetPrefix: '/p/'.$token.'/',
        );
    }

    private function token(Project $project, string $deploymentId): string
    {
        $payload = json_encode([
            'project' => $project->id,
            'deployment' => $deploymentId,
            'expires' => now()->addSeconds((int) config('luncur.preview_ttl', 900))->timestamp,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(Crypt::encryptString($payload), '+/', '-_'), '=');
    }

    /**
     * @return array{project: string, deployment: string, expires: int}
     */
    private function payload(string $token): array
    {
        try {
            $decoded = json_decode(
                Crypt::decryptString(strtr($token, '-_', '+/')),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
        } catch (DecryptException|\JsonException) {
            abort(404);
        }

        abort_unless(is_array($decoded), 404);

        $project = $decoded['project'] ?? null;
        $deployment = $decoded['deployment'] ?? null;
        $expires = $decoded['expires'] ?? null;

        abort_unless(is_string($project) && is_string($deployment) && is_int($expires), 404);
        abort_unless($expires > now()->timestamp, 404);

        return ['project' => $project, 'deployment' => $deployment, 'expires' => $expires];
    }
}
