<?php

namespace App\Services;

use App\Contracts\StorageCapacity;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ScheduledPublication;
use Illuminate\Support\Facades\File;

/**
 * Operational maintenance for the private site store.
 *
 * Every method is a dry run unless explicitly asked to act, because the store
 * holds the only copy of user content. Nothing here removes a deployment that
 * is referenced by a release, is the working copy, is pinned by a live share,
 * or is reserved by a pending scheduled publication.
 */
class StorageMaintenanceService
{
    public function __construct(
        private StorageCapacity $capacity,
        private DeploymentCommitter $committer,
        private ContentStore $content,
    ) {}

    /**
     * Site root for local compatibility and operator diagnostics.
     */
    public function sitesRoot(): string
    {
        return storage_path('app/private/'.StorageAreas::SITES);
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

        foreach (Deployment::query()->with('files')->lazy() as $deployment) {
            $projectId = (string) $deployment->project_id;

            if (! array_key_exists($projectId, $owners)
                || ($ownerId !== null && (int) $owners[$projectId] !== $ownerId)) {
                continue;
            }

            $prefix = $this->committer->prefixFor($projectId, $deployment->id);
            $reference = ContentDisk::isLocal()
                ? $this->committer->directoryFor($projectId, $deployment->id)
                : $prefix;
            $referenced[$this->key($reference)] = true;

            if (! $deployment->isReady()) {
                continue;
            }

            if (ContentDisk::isLocal()) {
                if (! File::isDirectory($reference)) {
                    $missing[] = $reference;

                    continue;
                }

                foreach ($deployment->files as $file) {
                    $absolute = $reference.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file->path);
                    if (! File::isFile($absolute)) {
                        $incomplete[] = $reference;
                        break;
                    }
                }

                continue;
            }

            if (! $this->content->hasFiles($prefix)) {
                $missing[] = $prefix;

                continue;
            }

            foreach ($deployment->files as $file) {
                if (! $this->content->exists($this->content->fileKey($prefix, $file->path))) {
                    $incomplete[] = $prefix;
                    break;
                }
            }
        }

        if (ContentDisk::isLocal()) {
            $sitesRoot = $this->sitesRoot();
            $projectDirectories = File::isDirectory($sitesRoot) ? File::directories($sitesRoot) : [];

            foreach ($projectDirectories as $projectDirectory) {
                $projectId = basename($projectDirectory);
                if ($ownerId !== null
                    && (! array_key_exists($projectId, $owners) || (int) $owners[$projectId] !== $ownerId)) {
                    continue;
                }

                $subdirectories = File::directories($projectDirectory);
                $unreferenced = array_values(array_filter(
                    $subdirectories,
                    fn (string $directory): bool => ! isset($referenced[$this->key($directory)]),
                ));

                if (! array_key_exists($projectId, $owners) && $unreferenced === $subdirectories) {
                    $orphanProjects[] = $projectDirectory;

                    continue;
                }

                foreach ($unreferenced as $directory) {
                    $orphans[] = $directory;
                }
            }
        } else {
            $byProject = [];
            foreach ($this->content->files(StorageAreas::prefix(StorageAreas::SITES)) as $key) {
                $segments = explode('/', trim($key, '/'));
                if (count($segments) < 4 || $segments[0] !== StorageAreas::SITES) {
                    continue;
                }

                $projectId = $segments[1];
                $prefix = StorageAreas::SITES.'/'.$projectId.'/'.$segments[2];
                $byProject[$projectId][$prefix] = true;
            }

            foreach ($byProject as $projectId => $prefixes) {
                if ($ownerId !== null
                    && (! array_key_exists($projectId, $owners) || (int) $owners[$projectId] !== $ownerId)) {
                    continue;
                }

                foreach (array_keys($prefixes) as $prefix) {
                    if (! isset($referenced[$this->key($prefix)])) {
                        $orphans[] = $prefix;
                    }
                }
            }
        }

        return [
            'orphan_directories' => array_values(array_unique($orphans)),
            'orphan_project_directories' => array_values(array_unique($orphanProjects)),
            'missing_directories' => array_values(array_unique($missing)),
            'incomplete_directories' => array_values(array_unique($incomplete)),
            'stale_staging' => $ownerId === null
                ? $this->staleDirectories(StorageAreas::workspacePath(StorageAreas::STAGING), 3600)
                : [],
            'stale_exports' => $ownerId === null
                ? $this->staleFiles(StorageAreas::workspacePath(StorageAreas::EXPORTS), 3600)
                : [],
            'stale_backups' => $ownerId === null ? $this->staleFiles($this->backupsRoot(), 3600) : [],
            'stale_incoming' => $ownerId === null
                ? $this->staleIncoming(self::INCOMING_MINIMUM_AGE)
                : [],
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
        return StorageAreas::workspacePath(StorageAreas::BACKUPS);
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
        return storage_path('app/private/deployments/'.StorageAreas::INCOMING);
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

        foreach ([...$report['orphan_directories'], ...$report['orphan_project_directories']] as $directory) {
            if (! $this->olderThan($directory, $minimumAgeSeconds)) {
                $kept++;

                continue;
            }

            if (ContentDisk::isLocal()) {
                File::deleteDirectory($directory);
            } else {
                $this->content->deletePrefix($directory);
            }
            $removed++;
        }

        foreach ($report['stale_staging'] as $directory) {
            if (! $this->olderThanLocal($directory, $minimumAgeSeconds)) {
                $kept++;

                continue;
            }

            File::deleteDirectory($directory);
            $removed++;
        }

        foreach ([...$report['stale_exports'], ...$report['stale_backups']] as $file) {
            if (! $this->olderThanLocal($file, $minimumAgeSeconds)) {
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

            if (ContentDisk::isLocal()) {
                File::delete($file);
            } else {
                $this->content->deleteKey($file);
            }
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
     * copy, live preview shares, and pending scheduled publications.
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
            $project->scheduledPublications()
                ->where('status', ScheduledPublication::STATUS_PENDING)
                ->pluck('deployment_id')
                ->all(),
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
            fn (string $directory): bool => $this->olderThanLocal($directory, $minimumAgeSeconds),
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
            if ($this->olderThanLocal($file->getPathname(), $minimumAgeSeconds)) {
                $stale[] = $file->getPathname();
            }
        }

        return $stale;
    }

    private function olderThan(string $path, int $minimumAgeSeconds): bool
    {
        if (! ContentDisk::isLocal()) {
            return $this->olderThanKey($this->content, $path, $minimumAgeSeconds);
        }

        $modified = @filemtime($path);

        return is_int($modified) && (time() - $modified) >= $minimumAgeSeconds;
    }

    /**
     * Local age check for a filesystem path.
     */
    private function olderThanLocal(string $path, int $minimumAgeSeconds): bool
    {
        $modified = @filemtime($path);

        return is_int($modified) && (time() - $modified) >= $minimumAgeSeconds;
    }

    /**
     * Age check for a durable object key.
     */
    private function olderThanKey(ContentStore $store, string $key, int $minimumAgeSeconds): bool
    {
        $modified = $store->lastModified($key) ?? $store->lastModifiedPrefix($key);

        return $modified !== null && (time() - $modified) >= $minimumAgeSeconds;
    }

    /**
     * Stale parked upload keys on the configured content disk.
     *
     * @return list<string>
     */
    private function staleIncoming(int $minimumAgeSeconds): array
    {
        if (ContentDisk::isLocal()) {
            return $this->staleFiles($this->incomingRoot(), $minimumAgeSeconds);
        }

        $prefix = $this->content->incomingPrefix();

        return array_values(array_filter(
            $this->content->files($prefix),
            fn (string $key): bool => $this->olderThanKey($this->content, $key, $minimumAgeSeconds),
        ));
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
