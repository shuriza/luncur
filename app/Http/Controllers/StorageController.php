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
 *
 * The ordinary actions are scoped to the caller's own account. Sweeping the
 * whole machine — every tenant's leftover directories, staging, exports, and
 * parked uploads — is an operator action (`prunePlatform`), because nothing
 * about a shared artefact proves which account it belonged to.
 */
class StorageController extends Controller
{
    /**
     * Artefacts younger than this may still be in flight, so they are kept.
     */
    private const MINIMUM_ARTEFACT_AGE = 3600;

    public function __construct(
        private StorageQuotaService $quota,
        private StorageMaintenanceService $maintenance,
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        /*
         * Every figure the page shows is aggregated in the listing query.
         * `projectUsage()`, `deployments()->count()`, and `retentionPlan()` were
         * each called once per project inside the map below, so a fifty-project
         * account issued well over a hundred extra queries — and `retentionPlan`
         * loaded every revision of every project just to read two integers.
         */
        $projects = $user->projects()
            ->withTrashed()
            ->withSum('deployments as usage_bytes', 'total_size')
            ->withCount('deployments')
            ->orderBy('name')
            ->get();

        return Inertia::render('storage/index', [
            'quota' => $this->quota->summary($user),
            'freeSpace' => $this->maintenance->freeSpace(),
            // Counts from the last inspect/prune, flashed by the redirect. A
            // full scan on every page load would be far too expensive.
            'maintenance' => $request->session()->get('maintenance'),
            'projects' => $projects->map(function (Project $project): array {
                $protected = $this->maintenance->protectedDeploymentIds($project);

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'slug' => $project->slug,
                    'isTrashed' => $project->trashed(),
                    'usage' => (int) ($project->usage_bytes ?? 0),
                    'deployments' => (int) $project->deployments_count,
                    'retention' => $this->maintenance->retentionPlanFromCounts(
                        total: (int) $project->deployments_count,
                        // Summed and counted in the database: the previous
                        // version loaded every revision of the project just to
                        // read two integers.
                        reclaimable: (int) $project->deployments()
                            ->whereNotIn('id', $protected)
                            ->sum('total_size'),
                        protected: count($protected),
                        unreferenced: (int) $project->deployments()
                            ->whereNotIn('id', $protected)
                            ->count(),
                    ),
                ];
            }),
        ]);
    }

    /**
     * Remove artefacts that are provably unreferenced and old enough.
     *
     * Scoped to the caller: another account's directory is not this account's
     * to delete, and the shared areas are not attributable at all.
     */
    public function prune(Request $request): RedirectResponse
    {
        return $this->runPrune($request->user()->id);
    }

    /**
     * Platform-wide maintenance pass: every tenant's leftovers.
     */
    public function prunePlatform(): RedirectResponse
    {
        Gate::authorize('operate');

        return $this->runPrune(null);
    }

    private function runPrune(?int $ownerId): RedirectResponse
    {
        $result = $this->maintenance->prune(self::MINIMUM_ARTEFACT_AGE, $ownerId);

        return back()
            ->with('maintenance', $this->counts($result['report'], $result['removed'], $result['kept']))
            ->with(
                'success',
                "{$result['removed']} berkas sementara dibersihkan, {$result['kept']} masih dipakai atau terlalu baru.",
            );
    }

    /**
     * Report what the store looks like without changing anything.
     */
    public function inspect(Request $request): RedirectResponse
    {
        $report = $this->maintenance->inspect($request->user()->id);

        $count = $this->issueCount($report);

        return back()
            ->with('maintenance', $this->counts($report))
            ->with(
                'success',
                $count === 0
                    ? 'Penyimpanan konsisten: tidak ada direktori yatim atau berkas sementara.'
                    : "Ditemukan {$count} hal yang perlu diperiksa pada penyimpanan.",
            );
    }

    public function purgeProject(Project $project): RedirectResponse
    {
        Gate::authorize('forceDelete', $project);

        // Deletion is two-stage: the project goes to the trash, and only then
        // can it be purged. A live project reaching this route is a mistake,
        // not a request to destroy it outright.
        if (! $project->trashed()) {
            return back()->with('error', 'Pindahkan proyek ke sampah sebelum menghapusnya permanen.');
        }

        $this->deployments->deleteProjectFiles($project);
        $this->projects->purge($project);

        return back()->with('success', 'Proyek dan seluruh revisinya dihapus permanen.');
    }

    /**
     * Every reported category counts towards the verdict. Leaving one out let
     * the page report a consistent store while that category kept growing.
     *
     * @param  array<string, list<string>>  $report
     */
    private function issueCount(array $report): int
    {
        return count($report['orphan_directories'])
            + count($report['orphan_project_directories'])
            + count($report['missing_directories'])
            + count($report['incomplete_directories'])
            + count($report['stale_staging'])
            + count($report['stale_exports'])
            + count($report['stale_backups'])
            + count($report['stale_incoming']);
    }

    /**
     * Counts for the storage page's maintenance summary.
     *
     * @param  array<string, list<string>>  $report
     * @return array<string, int|null>
     */
    private function counts(array $report, ?int $cleaned = null, ?int $kept = null): array
    {
        return [
            'orphan_directories' => count($report['orphan_directories']),
            'orphan_project_directories' => count($report['orphan_project_directories']),
            'missing_directories' => count($report['missing_directories']),
            'incomplete_directories' => count($report['incomplete_directories']),
            'stale_staging' => count($report['stale_staging']),
            'stale_exports' => count($report['stale_exports']),
            'stale_backups' => count($report['stale_backups']),
            'stale_incoming' => count($report['stale_incoming']),
            'cleaned' => $cleaned,
            'kept' => $kept,
        ];
    }
}
