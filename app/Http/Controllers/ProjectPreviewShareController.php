<?php

namespace App\Http\Controllers;

use App\Models\PreviewShare;
use App\Models\Project;
use App\Services\ProjectAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProjectPreviewShareController extends Controller
{
    public function __construct(private ProjectAccessService $access) {}

    public function store(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageMembers', $project);

        $validated = $request->validate([
            'deployment_id' => ['required', 'string', 'ulid'],
            'label' => ['nullable', 'string', 'max:100'],
            'ttl_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $result = $this->access->share(
            project: $project,
            actor: $request->user(),
            deploymentId: $validated['deployment_id'],
            label: $validated['label'] ?? null,
            ttlDays: $validated['ttl_days'] ?? null,
        );

        return back()
            ->with('success', 'Link berbagi dibuat. Salin sekarang; link lengkap tidak ditampilkan lagi.')
            ->with('shareUrl', route('shares.show', $result['token']));
    }

    public function destroy(Request $request, Project $project, PreviewShare $share): RedirectResponse
    {
        Gate::authorize('manageMembers', $project);
        abort_unless($share->project_id === $project->id, 404);

        $this->access->revokeShare($project, $request->user(), $share->id);

        return back()->with('success', 'Link berbagi dicabut.');
    }
}
