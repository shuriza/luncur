<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReviewReleaseApprovalRequest;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ReleaseApproval;
use App\Services\ReleaseApprovalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Requesting and deciding on publication when a project requires review.
 *
 * Every action re-reads the revision from the project, so an approval cannot be
 * granted for a revision belonging to somebody else's project even if the id
 * arrives by hand.
 */
class ReleaseApprovalController extends Controller
{
    public function __construct(private ReleaseApprovalService $approvals) {}

    /**
     * Ask for a revision to be published.
     */
    public function request(Request $request, Project $project, Deployment $deployment): RedirectResponse
    {
        Gate::authorize('publish', $project);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'configuration' => ['nullable', 'array'],
            'configuration.routing' => ['nullable', 'string', 'in:static,spa'],
            'configuration.not_found' => ['nullable', 'string', 'max:512'],
        ]);

        $this->approvals->request(
            project: $project,
            actor: $request->user(),
            deployment: $deployment,
            configuration: $this->configurationFor($project, $validated),
            note: $validated['note'] ?? null,
        );

        return back()->with('success', 'Permintaan rilis dikirim. Pemilik atau admin proyek harus menyetujuinya.');
    }

    public function approve(Request $request, Project $project, ReleaseApproval $approval): RedirectResponse
    {
        $this->approvals->approve($project, $request->user(), $approval);

        return back()->with('success', 'Permintaan rilis disetujui. Revisi ini sekarang dapat dipublikasikan.');
    }

    public function reject(ReviewReleaseApprovalRequest $request, Project $project, ReleaseApproval $approval): RedirectResponse
    {
        $this->approvals->reject($project, $request->user(), $approval, $request->validated('rejection_reason'));

        return back()->with('success', 'Permintaan rilis ditolak.');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{routing: string, not_found: string|null, redirects: list<array{from: string, to: string, status: int}>}
     */
    private function configurationFor(Project $project, array $validated): array
    {
        /** @var array{routing?: string|null, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>} $configuration */
        $configuration = $validated['configuration'] ?? [];
        $current = $project->servingConfiguration();

        return [
            'routing' => $configuration['routing'] ?? $current['routing'],
            'not_found' => $configuration['not_found'] ?? $current['not_found'],
            'redirects' => $current['redirects'],
        ];
    }
}
