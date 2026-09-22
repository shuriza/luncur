<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDeploymentFileRequest;
use App\Models\DeploymentFile;
use App\Models\Project;
use App\Services\SiteDeploymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class DeploymentFileController extends Controller
{
    public function __construct(private SiteDeploymentService $deployments) {}

    public function update(
        UpdateDeploymentFileRequest $request,
        Project $project,
        DeploymentFile $file,
    ): RedirectResponse {
        Gate::authorize('update', $project);
        abort_unless($project->currentDeployment, 404);

        $deployment = $this->deployments->deployEdit(
            project: $project,
            base: $project->currentDeployment,
            actor: $request->user(),
            file: $file,
            content: $request->validated('content'),
        );
        $newFile = $deployment->files->firstWhere('path', $file->path);

        return redirect()
            ->route('projects.show', ['project' => $project, 'file' => $newFile?->id])
            ->with('success', 'Perubahan disimpan sebagai deployment baru.');
    }
}
