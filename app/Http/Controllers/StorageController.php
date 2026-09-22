<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\StorageMaintenanceService;
use App\Services\StorageQuotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner-visible storage view: what is used, what retention would reclaim, and
 * whether the private store is consistent.
 *
 * Cleanup is never automatic here. The owner sees the plan, then decides.
 */
class StorageController extends Controller
{
    public function __construct(
        private StorageQuotaService $quota,
        private StorageMaintenanceService $maintenance,
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $projects = $user->projects()->withTrashed()->orderBy('name')->get();

        return Inertia::render('storage/index', [
            'quota' => $this->quota->summary($user),
            'freeSpace' => $this->maintenance->freeSpace(),
            'projects' => $projects->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'isTrashed' => $project->trashed(),
                'usage' => $this->quota->projectUsage($project),
                'deployments' => $project->deployments()->count(),
                'retention' => $this->maintenance->retentionPlan($project, 5),
            ]),
        ]);
    }

    /**
     * Remove artefacts that are provably unreferenced and old enough.
     */
    public function prune(): RedirectResponse
    {
        $result = $this->maintenance->prune();

        return back()->with(
            'success',
            "{$result['removed']} berkas sementara dibersihkan, {$result['kept']} masih dipakai atau terlalu baru.",
        );
    }

    /**
     * Report what the store looks like without changing anything.
     */
    public function inspect(): RedirectResponse
    {
        $report = $this->maintenance->inspect();

        $count = count($report['orphan_directories'])
            + count($report['missing_directories'])
            + count($report['incomplete_directories'])
            + count($report['stale_staging'])
            + count($report['stale_exports']);

        return back()->with(
            'success',
            $count === 0
                ? 'Penyimpanan konsisten: tidak ada direktori yatim atau berkas sementara.'
                : "Ditemukan {$count} hal yang perlu diperiksa pada penyimpanan.",
        );
    }

    public function purgeProject(Project $project): RedirectResponse
    {
        Gate::authorize('forceDelete', $project);

        $this->deployments->deleteProjectFiles($project);
        $this->projects->purge($project);

        return back()->with('success', 'Proyek dan seluruh revisinya dihapus permanen.');
    }
}
