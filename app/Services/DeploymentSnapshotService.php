<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Copies revisions around: restore a snapshot, restore individual files, and
 * export a revision as a ZIP.
 *
 * These flows all answer the same question — "take the bytes that already exist
 * and produce another revision or an archive" — and they share the rule that
 * makes restoring safe: a restore copies over the *working* copy and merges,
 * rather than replacing it, so restoring one file never discards other work.
 */
class DeploymentSnapshotService
{
    public function __construct(
        private DeploymentArchiveService $archives,
        private DeploymentFilePlanner $planner,
        private DeploymentCommitter $committer,
    ) {}

    /**
     * Copy an existing deployment into a brand new immutable snapshot.
     *
     * With `$paths === null` the whole snapshot is copied. Otherwise only the
     * listed paths are taken from the source and merged over the current
     * working copy.
     *
     * @param  list<string>|null  $paths
     */
    public function snapshot(
        Project $project,
        User $actor,
        Deployment $source,
        ?array $paths,
        ?int $expectedVersion,
        ?string $note = null,
        string $sourceLabel = 'restore',
        bool $allowForeignSource = false,
    ): Deployment {
        $sourceProject = $source->project;
        abort_unless($sourceProject instanceof Project, 404);
        abort_unless($source->isReady(), 404);

        $sameProject = $sourceProject->id === $project->id;
        abort_unless($sameProject || $allowForeignSource, 404);

        $staging = $this->archives->makeStagingDirectory();

        try {
            // The bytes always come from the project that owns the snapshot.
            $fromPrefix = $this->committer->prefix($sourceProject, $source);

            if ($paths === null) {
                if (! app(ContentStore::class)->materializePrefix($fromPrefix, $staging)) {
                    throw ValidationException::withMessages(['restore' => 'Snapshot tidak dapat disiapkan.']);
                }
            } else {
                $this->copySelectedFiles($project, $fromPrefix, $staging, $paths, $sameProject);
            }

            return $this->committer->publishDirectory(
                project: $project,
                actor: $actor,
                staging: $staging,
                source: $sourceLabel,
                originalName: $source->original_name,
                expectedVersion: $expectedVersion,
                note: $note,
            );
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);

            throw $exception;
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function copySelectedFiles(
        Project $project,
        string $fromPrefix,
        string $staging,
        array $paths,
        bool $sameProject,
    ): void {
        abort_unless($sameProject, 404);

        $base = $project->workingDeployment;
        $current = [];

        if ($base !== null) {
            foreach ($base->files as $file) {
                $current[mb_strtolower($file->path, 'UTF-8')] = $file->path;
            }

            if (! app(ContentStore::class)->materializePrefix(
                $this->committer->prefix($project, $base),
                $staging,
            )) {
                throw ValidationException::withMessages(['restore' => 'Ruang kerja tidak dapat disiapkan.']);
            }
        }

        foreach ($paths as $path) {
            // No trimming: an absolute path must be rejected, not silently
            // reinterpreted as a relative one.
            $normalized = str_replace('\\', '/', (string) $path);

            if (str_starts_with($normalized, '/')) {
                throw ValidationException::withMessages([
                    'restore' => "Path {$normalized} harus relatif terhadap root snapshot.",
                ]);
            }

            $this->archives->assertSafeRelativePath($normalized);

            // Copying onto a path that only differs in case would merge two
            // files into one on a case-insensitive filesystem, and the revision
            // would then be reported as containing a path it does not have.
            $this->planner->assertNoPathConflict($current, $normalized, $normalized, 'restore');

            $origin = app(ContentStore::class)->fileKey($fromPrefix, $normalized);
            if (! app(ContentStore::class)->exists($origin)) {
                throw ValidationException::withMessages([
                    'restore' => "File {$normalized} tidak ada pada deployment sumber.",
                ]);
            }

            $target = $this->archives->safeAbsolutePath($staging, $normalized);
            app(ContentStore::class)->materializeFile($origin, $target);

            $current[mb_strtolower($normalized, 'UTF-8')] = $normalized;
        }
    }

    /**
     * Build a ZIP of one revision's files. The caller must delete it after
     * sending it.
     */
    public function exportArchive(Project $project, Deployment $deployment): string
    {
        abort_unless($deployment->project_id === $project->id, 404);
        $files = $deployment->files()->orderBy('path')->get(['path']);
        abort_if($files->isEmpty(), 404);

        $workspace = app(LocalWorkspace::class);
        $archive = $workspace->makeTemporaryFile(StorageAreas::EXPORTS, 'deployment-');
        $directory = $workspace->makeDirectory(StorageAreas::STAGING);

        try {
            if (! app(ContentStore::class)->materializePrefix(
                $this->committer->prefix($project, $deployment),
                $directory,
            )) {
                throw new \RuntimeException('Deployment tidak dapat dibaca dari penyimpanan.');
            }

            $zip = new ZipArchive;
            if ($zip->open($archive, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Arsip unduhan tidak dapat dibuka.');
            }

            try {
                foreach ($files as $file) {
                    $absolute = $this->archives->safeAbsolutePath($directory, $file->path);
                    abort_unless(File::isFile($absolute), 404);
                    if (! $zip->addFile($absolute, $file->path)) {
                        throw new \RuntimeException('File deployment tidak dapat diarsipkan.');
                    }
                }
            } finally {
                if (! $zip->close()) {
                    throw new \RuntimeException('Arsip unduhan tidak dapat diselesaikan.');
                }
            }

            return $archive;
        } catch (\Throwable $exception) {
            File::delete($archive);

            throw $exception;
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
