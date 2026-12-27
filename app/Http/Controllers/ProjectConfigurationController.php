<?php

namespace App\Http\Controllers;

use App\Models\DeploymentWebhookDelivery;
use App\Models\Project;
use App\Services\DeploymentWebhookService;
use App\Services\ProjectReleaseService;
use App\Services\SitePasswordService;
use Closure;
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
    public function __construct(
        private ProjectReleaseService $releases,
        private DeploymentWebhookService $webhooks,
        private SitePasswordService $passwords,
    ) {}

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

        $this->webhooks->register($project, $validated['webhook_url'] ?? null);

        return back()->with('success', 'URL webhook disimpan.');
    }

    public function updateSitePassword(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $validated = $request->validate([
            'password' => [
                'bail', 'required', 'string', 'min:8', 'confirmed',
                static function (string $attribute, string $value, Closure $fail): void {
                    if (strlen($value) > SitePasswordService::MAX_PASSWORD_BYTES) {
                        $fail('Kata sandi situs maksimal 72 byte.');
                    } elseif (str_contains($value, "\0")) {
                        $fail('Kata sandi situs mengandung karakter yang tidak didukung.');
                    }
                },
            ],
        ]);

        $this->passwords->grant($project, $request->user(), $validated['password']);

        return back()->with('success', 'Kata sandi situs disimpan. Pengunjung yang sudah masuk harus memasukkan kata sandi yang baru.');
    }

    public function clearSitePassword(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $this->passwords->revoke($project, $request->user());

        return back()->with('success', 'Kata sandi situs dilepas. Website publik terbuka tanpa kata sandi.');
    }

    public function rotateWebhookSecret(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $secret = $this->webhooks->rotateSecret($project);

        return back()->with('webhook_secret', $secret)->with('success', 'Secret webhook diperbarui.');
    }

    /**
     * Send a delivery that has not succeeded again.
     *
     * The route is scope-bound, so a delivery from another project never
     * resolves here; that is a routing guarantee and not a substitute for the
     * ability check, which still runs.
     */
    public function retryWebhookDelivery(Project $project, DeploymentWebhookDelivery $webhookDelivery): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $this->webhooks->retry($webhookDelivery);

        return back()->with('success', 'Pengiriman webhook diantrekan ulang.');
    }
}
