<?php

namespace App\Services;

use App\Contracts\StorageCapacity;
use App\Models\Deployment;
use App\Models\Project;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Operational maintenance for the private site store.
 *
 * Every method is a dry run unless explicitly asked to act, because the store
 * holds the only copy of user content. Nothing here removes a deployment that
 * is referenced by a release, is the working copy, or is pinned by a live share.
 */
class StorageMaintenanceService
{
    public function __construct(
        private StorageCapacity $capacity,
        private DeploymentCommitter $committer,
    ) {}

    public function sitesRoot(): string
    {
        return StorageAreas::path(StorageAreas::SITES);
    }

    /**
     * With an owner id, only the artefacts that provably belong to that owner
     * are reported: site directories are attributable through
     * `sites/{projectId}/{deploymentId}` -> `projects.user_id`, including
     * trashed projects. Staging, exports, backups, and parked uploads are named
     * with random ULIDs and belong to nobody in particular, so a scoped run
     * neither reports nor removes them.
     *
     * @return array{
     *     orphan_directories: list<string>,
     *     orphan_project_directories: list<string>,
     *     missing_directories: list<string>,
     *     incomplete_directories: list<string>,
     *     stale_staging: list<string>,
     *     stale_exports: list<string>,
     *     stale_backups: list<string>,
     *     stale_incoming: list<string>
     * }
     */
    public function inspect(?int $ownerId = null): array
    {
        $orphans = [];
        $orphanProjects = [];
        $missing = [];
        $incomplete = [];
        $referenced = [];

        // A project in the trash still owns its files until it is purged, so
        // the owner map is built without the soft-delete scope.
        $owners = Project::withTrashed()->pluck('user_id', 'id')->all();

        // `lazy()` chunks and eager-loads, where `cursor()` streams rows one by
        // one and therefore ignores `with('files')` — which turned the file
        // check below into one query per deployment.
        foreach (Deployment::query()->with('files')->lazy() as $deployment) {
            $projectId = (string) $deployment->project_id;

            if (! array_key_exists($projectId, $owners)) {
                continue;
            }

            if ($ownerId !== null && (int) $owners[$projectId] !== $ownerId) {
                continue;
            }

            // One source for the layout: the same helper that writes these
            // directories, so maintenance cannot drift from the writer.
            $directory = $this->committer->directoryFor($projectId, $deployment->id);
            $referenced[$this->key($directory)] = true;

            /*
             * Only a ready revision owns a directory: the commit that gives a
             * revision its files is the same one that creates the directory.
             * A failed or still-processing revision has never had one, so
             * counting those as loss reported every rejected upload as data
             * loss and made the verdict useless.
             */
            if (! $deployment->isReady()) {
                continue;
            }

            if (! File::isDirectory($directory)) {
                $missing[] = $directory;

                continue;
            }

            foreach ($deployment->files as $file) {
                if (! File::isFile($directory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file->path))) {
                    $incomplete[] = $directory;
                    break;
                }
            }
        }

        // A fresh installation has no site directory yet, and a missing root is
        // "nothing to reconcile", not an error to raise at the operator.
        foreach (File::isDirectory($this->sitesRoot()) ? File::directories($this->sitesRoot()) : [] as $projectDirectory) {
            $projectId = basename($projectDirectory);

            // A directory that cannot be attributed to the caller is left out
            // entirely: reporting it would authorise deleting another tenant's
            // leftover.
            if ($ownerId !== null && (! array_key_exists($projectId, $owners) || (int) $owners[$projectId] !== $ownerId)) {
                continue;
            }

            $subdirectories = File::directories($projectDirectory);
            $unreferenced = array_values(array_filter(
                $subdirectories,
                fn (string $directory): bool => ! isset($referenced[$this->key($directory)]),
            ));

            // A project-level directory is only condemned when its row is gone
            // *and* nothing inside it is a referenced deployment: an
            // unreferenced subdirectory alone does not convict the parent.
            if (! array_key_exists($projectId, $owners) && $unreferenced === $subdirectories) {
                $orphanProjects[] = $projectDirectory;

                continue;
            }

            foreach ($unreferenced as $directory) {
                $orphans[] = $directory;
            }
        }

        return [
            'orphan_directories' => $orphans,
            'orphan_project_directories' => $orphanProjects,
            'missing_directories' => $missing,
            'incomplete_directories' => $incomplete,
            'stale_staging' => $ownerId === null ? $this->staleDirectories(StorageAreas::path(StorageAreas::STAGING), 3600) : [],
            'stale_exports' => $ownerId === null ? $this->staleFiles(StorageAreas::path(StorageAreas::EXPORTS), 3600) : [],
            'stale_backups' => $ownerId === null ? $this->staleFiles($this->backupsRoot(), 3600) : [],
            'stale_incoming' => $ownerId === null ? $this->staleFiles($this->incomingRoot(), self::INCOMING_MINIMUM_AGE) : [],
        ];
    }

    /**
     * Backup archives awaiting their response.
     *
     * `ProjectBackupService::export()` writes into this directory and the
     * download response deletes the file after sending it; a request that dies
     * in between leaves the archive behind, so it has to be swept here.
     */
    private function backupsRoot(): string
    {
        return StorageAreas::path(StorageAreas::BACKUPS);
    }

    /**
     * Parked uploads awaiting a queue worker.
     *
     * A queued deployment's archive lives here until the worker consumes it,
     * and a job that never runs — queue down, worker killed before its `finally`
     * — leaves the file behind. Nothing else notices it, so it has to be
     * reported here or it is invisible storage growth.
     */
    private function incomingRoot(): string
    {
        return StorageAreas::path('deployments/'.StorageAreas::INCOMING);
    }

    /**
     * A parked upload is only removable long after any queued job could still
     * claim it: the job retries for minutes, not days.
     */
    private const INCOMING_MINIMUM_AGE = 86400;

    /**
     * A path key that does not depend on the platform's separator.
     *
     * Directories enumerated from disk and paths assembled from IDs must compare
     * equal. On Windows they do not by default, and the consequence is severe:
     * every live deployment directory would look unreferenced, and `prune()`
     * would delete it.
     */
    private function key(string $path): string
    {
        return strtolower(str_replace('\\', '/', $path));
    }

    /**
     * Delete only artefacts that are provably unreferenced and old enough that
     * no in-flight request can still be writing them.
     *
     * With an owner id the pass is confined to that owner's site directories;
     * the shared, unattributable areas are left alone, because nothing proves
     * who a staging directory or a parked upload belongs to.
     *
     * @return array{removed: int, kept: int, report: array<string, list<string>>}
     */
    public function prune(int $minimumAgeSeconds = 3600, ?int $ownerId = null): array
    {
        $report = $this->inspect($ownerId);
        $removed = 0;
        $kept = 0;

        $directories = [
            ...$report['orphan_directories'],
            ...$report['orphan_project_directories'],
            ...$report['stale_staging'],
        ];

        foreach ($directories as $directory) {
            if (! $this->olderThan($directory, $minimumAgeSeconds)) {
                $kept++;

                continue;
            }

            File::deleteDirectory($directory);
            $removed++;
        }

        foreach ([...$report['stale_exports'], ...$report['stale_backups']] as $file) {
            if (! $this->olderThan($file, $minimumAgeSeconds)) {
                $kept++;

                continue;
            }

            File::delete($file);
            $removed++;
        }

        // Parked uploads get the age floor, not the caller's window: a queued
        // job may still be waiting for a worker, and deleting its archive would
        // fail a deployment the user already paid space for.
        $incomingFloor = max($minimumAgeSeconds, self::INCOMING_MINIMUM_AGE);

        foreach ($report['stale_incoming'] as $file) {
            if (! $this->olderThan($file, $incomingFloor)) {
                $kept++;

                continue;
            }

            File::delete($file);
            $removed++;
        }

        // The report is re-read after the pass so the caller can flash what is
        // actually left, not what was found before deleting.
        return ['removed' => $removed, 'kept' => $kept, 'report' => $this->inspect($ownerId)];
    }

    /**
     * Describe which revisions nothing references, without removing anything.
     *
     * Revisions are immutable by design and no route deletes a single one, so
     * this is information, not a reclaim plan: the bytes listed here are only
     * freed by removing the project itself. That is why the plan takes no
     * "keep the newest N" parameter — it could never change the outcome, since
     * every release deployment is already protected.
     *
     * @return array{
     *     candidates: list<array{id: string, size: int, reason: string}>,
     *     reclaimable: int,
     *     protected: int,
     *     total: int
     * }
     */
    public function retentionPlan(Project $project): array
    {
        $protectedIds = $this->protectedDeploymentIds($project);

        $candidates = [];
        $reclaimable = 0;
        $protected = 0;

        foreach ($project->deployments()->latest('id')->get() as $deployment) {
            if (in_array($deployment->id, $protectedIds, true)) {
                $protected++;

                continue;
            }

            $candidates[] = [
                'id' => $deployment->id,
                'size' => (int) $deployment->total_size,
                'reason' => 'Tidak dirujuk rilis, ruang kerja, atau link aktif. Revisi bersifat tetap: ruangnya hanya dibebaskan dengan menghapus proyek.',
            ];
            $reclaimable += (int) $deployment->total_size;
        }

        return [
            'candidates' => $candidates,
            'reclaimable' => $reclaimable,
            'protected' => $protected,
            'total' => count($candidates) + $protected,
            'unreferenced' => count($candidates),
        ];
    }

    /**
     * Build the plan from aggregate figures instead of loading every revision.
     *
     * The storage page lists many projects and only ever displays the counts —
     * never the candidate *list* — so it supplies them from aggregate queries
     * and avoids loading every revision of every project just to read integers.
     * `unreferenced` is the figure the list renders; `candidates` stays empty
     * because the list view has no place to show it.
     *
     * @return array{
     *     candidates: list<array{id: string, size: int, reason: string}>,
     *     reclaimable: int,
     *     protected: int,
     *     total: int,
     *     unreferenced: int
     * }
     */
    public function retentionPlanFromCounts(int $total, int $reclaimable, int $protected, int $unreferenced): array
    {
        return [
            'candidates' => [],
            'reclaimable' => $reclaimable,
            'protected' => $protected,
            'total' => $total,
            'unreferenced' => $unreferenced,
        ];
    }

    /**
     * Deployment ids that must never be reclaimed: every release, the working
     * copy, and any live preview share.
     *
     * @return list<string>
     */
    public function protectedDeploymentIds(Project $project): array
    {
        $protectedIds = $project->releases()->pluck('deployment_id')->all();
        $protectedIds[] = $project->working_deployment_id;
        $protectedIds = array_merge(
            $protectedIds,
            $project->previewShares()->whereNull('revoked_at')->pluck('deployment_id')->all(),
        );

        return array_values(array_filter($protectedIds, fn ($id): bool => $id !== null));
    }

    /**
     * @return list<string>
     */
    private function staleDirectories(string $root, int $minimumAgeSeconds): array
    {
        if (! File::isDirectory($root)) {
            return [];
        }

        return array_values(array_filter(
            File::directories($root),
            fn (string $directory): bool => $this->olderThan($directory, $minimumAgeSeconds),
        ));
    }

    /**
     * @return list<string>
     */
    private function staleFiles(string $root, int $minimumAgeSeconds): array
    {
        if (! File::isDirectory($root)) {
            return [];
        }

        $stale = [];
        foreach (File::files($root) as $file) {
            if ($this->olderThan($file->getPathname(), $minimumAgeSeconds)) {
                $stale[] = $file->getPathname();
            }
        }

        return $stale;
    }

    private function olderThan(string $path, int $minimumAgeSeconds): bool
    {
        $modified = @filemtime($path);

        return is_int($modified) && (time() - $modified) >= $minimumAgeSeconds;
    }

    /**
     * Free space reported by the filesystem, used by the operator panel.
     */
    public function freeSpace(): ?int
    {
        return $this->capacity->freeBytes();
    }

    /**
     * Free bytes below which the store counts as running low. Shared with the
     * health probe so the doctor and the probe cannot disagree about one disk.
     */
    public function lowWaterMarkBytes(): int
    {
        return $this->capacity->lowWaterMarkBytes();
    }
}
