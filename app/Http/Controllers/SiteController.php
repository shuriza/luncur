<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\SiteResponseService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SiteController extends Controller
{
    public function __construct(private SiteResponseService $sites) {}

    public function public(Project $project, ?string $path = null): Response|BinaryFileResponse
    {
        $project->load('currentDeployment');

        return $this->sites->response($project, $path);
    }

    public function preview(Project $project, ?string $path = null): RedirectResponse
    {
        Gate::authorize('view', $project);
        abort_unless($project->current_deployment_id, 404);
        $token = rtrim(strtr(Crypt::encryptString(json_encode([
            'project' => $project->id,
            'deployment' => $project->current_deployment_id,
            'expires' => now()->addMinutes(15)->timestamp,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return redirect('/p/'.$token.'/'.ltrim($path ?? '', '/'));
    }

    public function capability(string $token, ?string $path = null): Response|BinaryFileResponse
    {
        try {
            $payload = json_decode(Crypt::decryptString(strtr($token, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $exception) {
            abort(404);
        }

        abort_unless(is_array($payload) && ($payload['expires'] ?? 0) > now()->timestamp, 404);
        $project = Project::findOrFail($payload['project'] ?? '');
        $deployment = $project->deployments()->findOrFail($payload['deployment'] ?? '');
        $project->setRelation('currentDeployment', $deployment);

        return $this->sites->response($project, $path, requirePublished: false, assetPrefix: '/p/'.$token.'/');
    }
}
