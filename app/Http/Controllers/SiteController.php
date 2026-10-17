<?php

namespace App\Http\Controllers;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use App\Services\ProjectAccessService;
use App\Services\ProjectTrafficService;
use App\Services\SiteResponseService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SiteController extends Controller
{
    public function __construct(
        private SiteResponseService $sites,
        private ProjectAccessService $access,
        private ProjectTrafficService $traffic,
    ) {}

    public function public(Request $request, string $project, ?string $path = null): Response|BinaryFileResponse|StreamedResponse
    {
        $custom = $this->access->resolveHost($request->getHost());
        if ($custom instanceof Project) {
            $model = $custom;
        } else {
            $model = $this->sites->resolveBySlug($project);
        }

        abort_unless($model instanceof Project && $model->isPubliclyServable(), 404);

        $response = $this->servePublished($model, $path);
        if ($request->isMethod('GET')
            && $response->getStatusCode() === 200
            && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            && $this->sites->isDocumentRequest($path)) {
            $normalizedPath = trim(str_replace('\\', '/', rawurldecode($path ?? '')), '/');
            $this->traffic->recordPublicDocument($model, $normalizedPath);
        }

        if ($custom instanceof Project) {
            $canonicalPath = trim(str_replace('\\', '/', rawurldecode($path ?? '')), '/');
            $response->headers->set(
                'Link',
                '<'.rtrim(config('app.url'), '/').'/s/'.$model->slug.($canonicalPath === '' ? '/' : '/'.$canonicalPath).'>; rel="canonical"',
            );
            $response->headers->set('X-Luncur-Domain', $request->getHost());

            return $response;
        }

        return $response;
    }

    /** Serve a verified custom host. The host router calls this before path routing. */
    public function serveCustomDomain(Request $request, Project $project, ?string $path = null): Response|BinaryFileResponse|StreamedResponse
    {
        $response = $this->servePublished($project, $path);
        if ($request->isMethod('GET')
            && $response->getStatusCode() === 200
            && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            && $this->sites->isDocumentRequest($path)) {
            $normalizedPath = trim(str_replace('\\', '/', rawurldecode($path ?? '')), '/');
            $this->traffic->recordPublicDocument($project, $normalizedPath);
        }

        $response->headers->set(
            'Link',
            '<'.rtrim(config('app.url'), '/').'/s/'.$project->slug.($path === null ? '/' : '/'.ltrim($path, '/')).'>; rel="canonical"',
        );
        $response->headers->set('X-Luncur-Domain', strtolower($request->getHost()));

        return $response;
    }

    /**
     * Read-only access to a pinned deployment through a revocable share link.
     */
    public function share(string $token, ?string $path = null): Response|BinaryFileResponse|StreamedResponse
    {
        $resolved = $this->access->resolveShare($token);
        abort_unless($resolved !== null, 404);

        $project = $resolved['project'];
        $share = $resolved['share'];
        $deployment = $share->deployment;

        $response = $this->sites->response(
            project: $project,
            deployment: $deployment,
            requestedPath: $path,
            configuration: $this->configurationFor($project, $deployment),
            assetPrefix: '/sh/'.$token.'/',
        );

        // One page view is the document plus the assets it pulls in, so a visit
        // is counted once, for a document, and only after the response is known
        // to have been served: counting a request for a missing page reported a
        // visit for a 404.
        if ($response->getStatusCode() === 200 && $this->sites->isDocumentRequest($path)) {
            $this->access->countVisit($share);
        }

        return $response;
    }

    /**
     * Immutable per-revision asset URL.
     *
     * Only deployments that belong to a published release, or are the current
     * working copy of their owner, are reachable. A guessed deployment ID for
     * someone else's private work returns 404.
     */
    public function versioned(Request $request, Project $project, Deployment $deployment, ?string $path = null): Response|BinaryFileResponse|StreamedResponse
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
            configuration: $this->configurationFor($project, $deployment),
            assetPrefix: $this->assetPrefix($project, $deployment->id),
        );
    }

    private function servePublished(Project $project, ?string $path): Response|BinaryFileResponse|StreamedResponse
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
                'redirects' => $release->configuration['redirects'] ?? [],
            ],
            assetPrefix: $this->assetPrefix($project, $release->deployment_id),
            redirectPrefix: '/s/'.rawurlencode($project->slug).'/',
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
     * Serving configuration that belongs to one pinned deployment.
     *
     * A share, a versioned asset URL and a preview capability are all pinned to
     * a single immutable revision, so the rules they are served under must come
     * from the release that published that revision. Reading the project's
     * current configuration instead made an old static revision start serving
     * the SPA shell after the project was reconfigured, and made a `not_found`
     * document the pinned revision does not contain turn every missing path
     * into a bare 404.
     *
     * A deployment that was never released has no captured configuration, so it
     * falls back to the project's current one.
     *
     * @return array{routing: string, not_found: string|null, redirects: list<array{from: string, to: string, status: int}>}
     */
    private function configurationFor(Project $project, Deployment $deployment): array
    {
        $release = $project->releases()
            ->where('deployment_id', $deployment->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($release instanceof Release) {
            return [
                'routing' => $release->routing(),
                'not_found' => $release->notFoundDocument(),
                'redirects' => $release->configuration['redirects'] ?? [],
            ];
        }

        return $project->servingConfiguration();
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

    public function capability(string $token, ?string $path = null): Response|BinaryFileResponse|StreamedResponse
    {
        $payload = $this->payload($token);
        $project = Project::withTrashed()->find($payload['project']);
        abort_unless($project instanceof Project && ! $project->trashed() && ! $project->isSuspended(), 404);

        $deployment = $project->deployments()->find($payload['deployment']);
        abort_unless($deployment instanceof Deployment, 404);

        return $this->sites->response(
            project: $project,
            deployment: $deployment,
            requestedPath: $path,
            configuration: $this->configurationFor($project, $deployment),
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
