<?php

namespace App\Http\Controllers;

use App\Models\Deployment;
use App\Models\Project;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\StorageMaintenanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operator surface for incidents.
 *
 * Operators act on platform state (suspend, resume, inspect storage) but do not
 * automatically gain read access to private site content. Every action here is
 * recorded as an activity event.
 */
class OperatorController extends Controller
{
    public function __construct(
        private ProjectReleaseService $releases,
        private StorageMaintenanceService $maintenance,
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeOperator($request);

        return Inertia::render('operator/index', [
            'projects' => Project::query()
                ->with('user:id,name,email')
                ->latest('updated_at')
                ->limit(100)
                ->get()
                ->map(fn (Project $project): array => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'slug' => $project->slug,
                    'owner' => $project->user?->email,
                    'isSuspended' => $project->isSuspended(),
                    'reason' => $project->suspension_reason,
                    'suspendedAt' => $project->suspended_at?->toIso8601String(),
                    'deployments' => $project->deployments()->count(),
                ]),
            'storage' => $this->maintenance->inspect(),
            'freeSpace' => $this->maintenance->freeSpace(),
            'queuedJobs' => DB::table('jobs')->count(),
            'failedJobs' => DB::table('failed_jobs')->count(),
            'counts' => [
                'projects' => Project::count(),
                'trashed' => Project::onlyTrashed()->count(),
                'suspended' => Project::whereNotNull('suspended_at')->count(),
                'deployments' => Deployment::count(),
            ],
        ]);
    }

    public function suspend(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeOperator($request);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->releases->suspend($project, $request->user(), $validated['reason']);

        return back()->with('success', "Proyek {$project->name} ditangguhkan.");
    }

    public function resume(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeOperator($request);

        $this->releases->resume($project, $request->user());

        return back()->with('success', "Penangguhan {$project->name} dibuka.");
    }

    public function purgeProject(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeOperator($request);

        $this->deployments->deleteProjectFiles($project);
        $this->projects->purge($project);

        return back()->with('success', 'Proyek dihapus permanen.');
    }

    private function authorizeOperator(Request $request): void
    {
        $email = $request->user()?->email;
        $operators = config('luncur.operator_emails', []);

        abort_unless(
            is_string($email) && is_array($operators) && in_array($email, $operators, true),
            403,
        );
    }
}
