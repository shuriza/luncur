<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\DeploymentWebhookService;
use App\Services\ProjectReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Changes how an already-published project is served without touching files.
 *
 * Publishing a new release that points at the same deployment keeps the
 * configuration versioned with the release, so a later rollback restores the
 * routing behaviour that belonged to that content.
 */
class ProjectConfigurationController extends Controller
{
    public function __construct(private ProjectReleaseService $releases) {}

    public function update(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:0'],
            'routing' => ['required', 'string', 'in:static,spa'],
            'not_found' => ['nullable', 'string', 'max:512'],
            'redirects' => ['sometimes', 'array', 'list', 'max:50'],
        ]);

        $this->releases->reconfigure(
            project: $project,
            actor: $request->user(),
            configuration: [
                'routing' => $validated['routing'],
                'not_found' => $validated['not_found'] ?? null,
                'redirects' => $validated['redirects'] ?? $project->servingConfiguration()['redirects'],
            ],
            expectedVersion: $validated['base_version'] ?? null,
        );

        return back()->with('success', 'Pengaturan rilis disimpan sebagai rilis baru.');
    }

    public function updateWebhook(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $validated = $request->validate([
            'webhook_url' => ['nullable', 'string', 'max:2048'],
        ]);

        app(DeploymentWebhookService::class)->register($project, $validated['webhook_url'] ?? null);

        return back()->with('success', 'URL webhook disimpan.');
    }

    public function rotateWebhookSecret(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $secret = app(DeploymentWebhookService::class)->rotateSecret($project);

        return back()->with('webhook_secret', $secret)->with('success', 'Secret webhook diperbarui.');
    }
}
