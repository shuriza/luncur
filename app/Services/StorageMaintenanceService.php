<?php

namespace App\Services;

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
    public function sitesRoot(): string
    {
        return storage_path('app/private/sites');
    }

    /**
     * @return array{
     *     orphan_directories: list<string>,
     *     missing_directories: list<string>,
     *     incomplete_directories: list<string>,
     *     stale_staging: list<string>,
     *     stale_exports: list<string>,
     *     stale_incoming: list<string>
     * }
     */
    public function inspect(): array
    {
        $orphans = [];
        $missing = [];
        $incomplete = [];
        $referenced = [];

        foreach (Deployment::query()->with('files')->cursor() as $deployment) {
            $project = Project::withTrashed()->find($deployment->project_id);
            if ($project === null) {
                continue;
            }

            $directory = storage_path("app/private/sites/{$project->id}/{$deployment->id}");
            $referenced[$this->key($directory)] = true;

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
            foreach (File::directories($projectDirectory) as $deploymentDirectory) {
                if (! isset($referenced[$this->key($deploymentDirectory)])) {
                    $orphans[] = $deploymentDirectory;
                }
            }
        }

        return [
            'orphan_directories' => $orphans,
            'missing_directories' => $missing,
            'incomplete_directories' => $incomplete,
            'stale_staging' => $this->staleDirectories(storage_path('app/private/staging'), 3600),
            'stale_exports' => $this->staleFiles(storage_path('app/private/exports'), 3600),
            'stale_incoming' => $this->staleFiles($this->incomingRoot(), self::INCOMING_MINIMUM_AGE),
        ];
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
        return storage_path('app/private/deployments/incoming');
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
     * @return array{removed: int, kept: int}
     */
    public function prune(int $minimumAgeSeconds = 3600): array
    {
        $report = $this->inspect();
        $removed = 0;
        $kept = 0;

        foreach ([...$report['orphan_directories'], ...$report['stale_staging']] as $directory) {
            if (! $this->olderThan($directory, $minimumAgeSeconds)) {
                $kept++;

                continue;
            }

            File::deleteDirectory($directory);
            $removed++;
        }

        foreach ($report['stale_exports'] as $file) {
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

        return ['removed' => $removed, 'kept' => $kept];
    }

    /**
     * Describe what retention would remove, without removing anything.
     *
     * @return array{
     *     candidates: list<array{id: string, size: int, reason: string}>,
     *     reclaimable: int,
     *     protected: int
     * }
     */
    public function retentionPlan(Project $project, int $keepReleases): array
    {
        $protectedIds = $project->releases()->pluck('deployment_id')->all();
        $protectedIds[] = $project->working_deployment_id;
        $protectedIds = array_merge(
            $protectedIds,
            $project->previewShares()->whereNull('revoked_at')->pluck('deployment_id')->all(),
        );

        $candidates = [];
        $reclaimable = 0;
        $protected = 0;

        $deployments = $project->deployments()->latest('id')->get();
        $published = $project->releases()->latest('id')->limit($keepReleases)->pluck('deployment_id')->all();

        foreach ($deployments as $deployment) {
            $isProtected = in_array($deployment->id, $protectedIds, true)
                || in_array($deployment->id, $published, true);

            if ($isProtected) {
                $protected++;

                continue;
            }

            $candidates[] = [
                'id' => $deployment->id,
                'size' => (int) $deployment->total_size,
                'reason' => 'Tidak dirujuk rilis, ruang kerja, atau link aktif.',
            ];
            $reclaimable += (int) $deployment->total_size;
        }

        return [
            'candidates' => $candidates,
            'reclaimable' => $reclaimable,
            'protected' => $protected,
        ];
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
        $root = Storage::disk('local')->path('');

        $free = @disk_free_space($root);

        return is_float($free) ? (int) $free : null;
    }
}
