<?php

namespace App\Services;

use App\Exceptions\StaleProjectException;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Support\DeploymentRules;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Uploads binary assets as a new revision.
 *
 * Binary content cannot travel through the JSON file-operation path, so the
 * bytes are written straight into staging. This is its own collaborator rather
 * than another method on the planner because the concern is different: the
 * planner validates and applies *text* operations, while this writes opaque
 * bytes and must therefore enforce its own size and path rules.
 *
 * Existing paths are replaced in place, which is how "replace this image" works
 * without a second endpoint — but a name that only differs in case is still a
 * collision, because on a case-insensitive filesystem it is the same file.
 */
class DeploymentAssetService
{
    public function __construct(
        private DeploymentArchiveService $archives,
        private DeploymentFilePlanner $planner,
        private DeploymentCommitter $committer,
    ) {}

    /**
     * @param  array<string, string>  $contents  path => raw bytes
     */
    public function add(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $contents,
    ): Deployment {
        if ($contents === []) {
            throw ValidationException::withMessages(['assets' => 'Tidak ada berkas yang dikirim.']);
        }

        $project->refresh();
        if ($expectedVersion !== null && $project->lock_version !== $expectedVersion) {
            throw StaleProjectException::forField('base_version');
        }

        $base = $project->workingDeployment;
        abort_unless($base instanceof Deployment, 404);

        // An asset upload produces the same file set as the editor's, so it
        // obeys the same path rules. Without this, a name that differs only in
        // case silently replaced the existing file instead of being refused.
        $current = [];
        foreach ($base->files as $file) {
            $current[mb_strtolower($file->path, 'UTF-8')] = $file->path;
        }

        $total = 0;
        foreach ($contents as $path => $bytes) {
            $normalized = str_replace('\\', '/', (string) $path);
            $this->archives->assertSafeRelativePath($normalized);
            $this->planner->assertNoPathConflict($current, $normalized, $normalized, 'assets');
            $current[mb_strtolower($normalized, 'UTF-8')] = $normalized;
            $total += strlen($bytes);
        }

        if ($total > DeploymentRules::MAX_UPLOAD_BYTES) {
            throw ValidationException::withMessages([
                'assets' => 'Total ukuran aset melebihi batas 15 MB.',
            ]);
        }

        $staging = $this->archives->makeStagingDirectory();

        try {
            if (! app(ContentStore::class)->materializePrefix(
                $this->committer->prefix($project, $base),
                $staging,
            )) {
                throw ValidationException::withMessages(['assets' => 'Revisi tidak dapat disiapkan.']);
            }

            foreach ($contents as $path => $bytes) {
                $normalized = str_replace('\\', '/', (string) $path);
                $target = $this->archives->safeAbsolutePath($staging, $normalized);
                File::ensureDirectoryExists(dirname($target));

                if (File::put($target, $bytes) !== strlen($bytes)) {
                    throw ValidationException::withMessages(['assets' => "Aset {$normalized} tidak dapat disimpan."]);
                }
            }

            return $this->committer->publishDirectory(
                project: $project,
                actor: $actor,
                staging: $staging,
                source: 'upload',
                originalName: implode(', ', array_keys($contents)),
                expectedVersion: $expectedVersion,
            );
        } catch (ValidationException $exception) {
            File::deleteDirectory($staging);

            throw ValidationException::withMessages($this->planner->remapErrors($exception->errors(), 'assets'));
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);

            throw $exception;
        }
    }
}
