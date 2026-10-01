<?php

namespace App\Services;

use App\Exceptions\StaleProjectException;
use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\DeploymentFile;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class SiteDeploymentService
{
    public const MAX_UPLOAD_BYTES = 15 * 1024 * 1024;

    public const MAX_EXTRACTED_BYTES = 50 * 1024 * 1024;

    public const MAX_FILES = 2000;

    public const MAX_EDIT_BYTES = 2 * 1024 * 1024;

    public const MIME_TYPES = [
        'css' => 'text/css',
        'htm' => 'text/html',
        'html' => 'text/html',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'json' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'svg' => 'image/svg+xml',
        'xml' => 'application/xml',
        'txt' => 'text/plain',
        'md' => 'text/markdown',
        'wasm' => 'application/wasm',
    ];

    /** @var list<string> */
    private const EDITABLE_EXTENSIONS = ['css', 'htm', 'html', 'js', 'mjs', 'json', 'webmanifest', 'md', 'svg', 'txt', 'xml'];

    public function deployUpload(
        Project $project,
        User $actor,
        UploadedFile $upload,
        ?int $expectedVersion = null,
        ?string $note = null,
    ): Deployment {
        if ($upload->getSize() > self::MAX_UPLOAD_BYTES) {
            throw ValidationException::withMessages(['upload' => 'Ukuran upload maksimal 15 MB.']);
        }

        // Every revision is kept, so the account limit is checked against the
        // whole store rather than only the active snapshot.
        $size = (int) $upload->getSize();
        app(StorageQuotaService::class)->assertCapacity($project->user, $size * 2);

        $deployment = $this->createProcessingDeployment(
            project: $project,
            actor: $actor,
            source: 'upload',
            originalName: $upload->getClientOriginalName(),
            expectedVersion: $expectedVersion,
            note: $note,
            reservedSize: $size * 2,
        );

        return $this->prepareReservedDeployment($deployment, $upload, $project);
    }

    /**
     * Reserve a revision row before its files exist.
     *
     * The row is visible immediately, which is what lets a queued upload report
     * progress and lets a failure explain itself instead of vanishing. The space
     * a job holds is recorded as `reserved_size`, so two concurrent uploads
     * cannot both spend the same allowance.
     */
    public function createProcessingDeployment(
        Project $project,
        User $actor,
        string $source,
        ?string $originalName,
        ?int $expectedVersion,
        ?string $note,
        int $reservedSize,
    ): Deployment {
        return DB::transaction(function () use (
            $project,
            $actor,
            $source,
            $originalName,
            $expectedVersion,
            $note,
            $reservedSize,
        ): Deployment {
            $current = Project::whereKey($project->id)->lockForUpdate()->first();
            if (! $current instanceof Project) {
                abort(404);
            }
            $owner = User::whereKey($current->user_id)->lockForUpdate()->firstOrFail();
            app(StorageQuotaService::class)->assertCapacity($owner, $reservedSize);
            if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
                throw StaleProjectException::forField('base_version');
            }

            return $project->deployments()->create([
                'actor_id' => $actor->id,
                'source' => $source,
                'original_name' => $originalName,
                'file_count' => 0,
                'total_size' => 0,
                'reserved_size' => $reservedSize,
                'status' => Deployment::STATUS_PROCESSING,
                'heartbeat_at' => now(),
                'note' => $note,
                'published_at' => now(),
            ]);
        });
    }

    /**
     * Unpack a stored upload into a reserved revision and commit it.
     *
     * A failure is recorded on the revision itself before the exception travels
     * on, so the reason survives the request that triggered it.
     */
    public function prepareReservedDeployment(
        Deployment $deployment,
        UploadedFile $upload,
        ?Project $project = null,
    ): Deployment {
        // The caller's project instance is refreshed by the commit, so pass it
        // through instead of loading a second instance that nobody holds.
        $project ??= $deployment->project;
        if (! $project instanceof Project) {
            abort(404);
        }

        $staging = $this->makeStagingDirectory();

        try {
            $extension = strtolower($upload->getClientOriginalExtension());

            if (in_array($extension, ['html', 'htm'], true)) {
                if (! File::copy($upload->getRealPath(), $staging.DIRECTORY_SEPARATOR.'index.html')) {
                    throw ValidationException::withMessages(['upload' => 'File HTML tidak dapat disimpan.']);
                }
            } elseif ($extension === 'zip') {
                $this->extractZip($upload->getRealPath(), $staging);
            } else {
                throw ValidationException::withMessages([
                    'upload' => 'Gunakan file HTML, HTM, atau ZIP.',
                ]);
            }

            return $this->commitStaging($deployment, $project, $staging);
        } catch (\Throwable $exception) {
            $this->failDeployment($deployment, $this->failureReason($exception));

            throw $exception;
        } finally {
            /*
             * The commit consumes the staging directory by moving it, so this
             * only fires when the work was abandoned: a rejected archive, or a
             * duplicate attempt that found the revision already committed and
             * returned the existing one. Without it, each of those left a full
             * copy of the site behind.
             */
            if (File::isDirectory($staging)) {
                File::deleteDirectory($staging);
            }
        }
    }

    /**
     * Mark a revision as failed and release the space it reserved.
     */
    public function failDeployment(Deployment $deployment, string $reason): void
    {
        $deployment->forceFill([
            'status' => Deployment::STATUS_FAILED,
            'failure_reason' => Str::limit($reason, 500, ''),
            'reserved_size' => 0,
            'heartbeat_at' => null,
        ])->save();
    }

    /**
     * A validation failure carries its explanation in the error bag, not in the
     * exception message, so unwrap it before storing.
     */
    private function failureReason(\Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            $messages = array_merge(...array_values($exception->errors()));

            if ($messages !== []) {
                return (string) reset($messages);
            }
        }

        return $exception->getMessage() !== '' ? $exception->getMessage() : 'Revisi tidak dapat disiapkan.';
    }

    public function deployEdit(
        Project $project,
        Deployment $base,
        User $actor,
        DeploymentFile $file,
        string $content,
        ?int $expectedVersion = null,
    ): Deployment {
        if ($base->project_id !== $project->id || $file->deployment_id !== $base->id || ! $file->editable) {
            abort(404);
        }

        if (strlen($content) > self::MAX_EDIT_BYTES) {
            throw ValidationException::withMessages([
                'content' => 'Ukuran file hasil edit maksimal 2 MB.',
            ]);
        }

        if (! $this->isText($content)) {
            throw ValidationException::withMessages(['content' => 'Editor hanya mendukung teks UTF-8, bukan file biner.']);
        }

        $source = $this->directory($project, $base);
        $staging = $this->makeStagingDirectory();

        try {
            if (! File::copyDirectory($source, $staging)) {
                throw ValidationException::withMessages([
                    'content' => 'Revisi tidak dapat disiapkan. Coba lagi.',
                ]);
            }

            $target = $this->safeAbsolutePath($staging, $file->path);
            File::ensureDirectoryExists(dirname($target));
            if (File::put($target, $content) !== strlen($content)) {
                throw ValidationException::withMessages(['content' => 'Perubahan tidak dapat disimpan.']);
            }

            return $this->publishDirectory(
                project: $project,
                actor: $actor,
                staging: $staging,
                source: 'editor',
                originalName: $file->path,
                expectedVersion: $expectedVersion,
            );
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);

            throw $exception;
        }
    }

    public function manageFile(
        Project $project, User $actor, ?int $expectedVersion, string $operation,
        ?DeploymentFile $file = null, ?string $path = null, string $content = '',
    ): Deployment {
        abort_unless(in_array($operation, ['create', 'rename', 'delete'], true), 404);
        abort_unless($operation === 'create' || ($file instanceof DeploymentFile), 404);

        $operations = [[
            'type' => $operation,
            'path' => $file === null ? ($path ?? '') : $file->path,
            'target' => $path,
            'content' => $content,
        ]];

        return $this->applyOperations($project, $actor, $expectedVersion, $operations, 'editor', $file);
    }

    /**
     * Apply several file operations as one immutable revision. Every operation
     * is validated against the resulting file set before anything is written,
     * so a single bad entry cannot leave a half-applied revision behind.
     *
     * @param  list<array{type: string, path: string, target?: string|null, content?: string|null}>  $operations
     */
    public function manageFiles(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $operations,
    ): Deployment {
        if ($operations === []) {
            throw ValidationException::withMessages(['operations' => 'Tidak ada operasi file yang dikirim.']);
        }

        return $this->applyOperations(
            $project,
            $actor,
            $expectedVersion,
            $operations,
            'editor',
            errorField: 'operations',
        );
    }

    /**
     * Save edited content for several existing files as one revision.
     *
     * @param  array<string, string>  $contents  path => new content
     */
    public function editFiles(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $contents,
    ): Deployment {
        $operations = [];
        foreach ($contents as $path => $content) {
            $operations[] = [
                'type' => 'edit',
                'path' => (string) $path,
                'target' => (string) $path,
                'content' => $content,
            ];
        }

        if ($operations === []) {
            throw ValidationException::withMessages(['files' => 'Tidak ada perubahan yang dikirim.']);
        }

        return $this->applyOperations(
            $project,
            $actor,
            $expectedVersion,
            $operations,
            'editor',
            errorField: 'files',
        );
    }

    /**
     * Add or replace binary assets as one revision.
     *
     * Binary content cannot travel through the JSON file-operation path, so the
     * bytes are written straight into staging. Existing paths are replaced in
     * place, which is how "replace this image" works without a second endpoint.
     *
     * @param  array<string, string>  $contents  path => raw bytes
     */
    public function addBinaryFiles(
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

        // An asset upload is the same file set as the editor's, so it obeys the
        // same path rules. Without this, a name that differs only in case
        // silently replaced the existing file instead of being refused.
        $current = [];
        foreach ($base->files as $file) {
            $current[mb_strtolower($file->path, 'UTF-8')] = $file->path;
        }

        $total = 0;
        foreach ($contents as $path => $bytes) {
            $normalized = str_replace('\\', '/', (string) $path);
            $this->assertSafeRelativePath($normalized);
            $this->assertNoPathConflict($current, $normalized, $normalized, 'assets');
            $current[mb_strtolower($normalized, 'UTF-8')] = $normalized;
            $total += strlen($bytes);
        }

        if ($total > self::MAX_UPLOAD_BYTES) {
            throw ValidationException::withMessages([
                'assets' => 'Total ukuran aset melebihi batas 15 MB.',
            ]);
        }

        $staging = $this->makeStagingDirectory();

        try {
            if (! File::copyDirectory($this->directory($project, $base), $staging)) {
                throw ValidationException::withMessages(['assets' => 'Revisi tidak dapat disiapkan.']);
            }

            foreach ($contents as $path => $bytes) {
                $normalized = str_replace('\\', '/', (string) $path);
                $target = $this->safeAbsolutePath($staging, $normalized);
                File::ensureDirectoryExists(dirname($target));

                if (File::put($target, $bytes) !== strlen($bytes)) {
                    throw ValidationException::withMessages(['assets' => "Aset {$normalized} tidak dapat disimpan."]);
                }
            }

            return $this->publishDirectory(
                project: $project,
                actor: $actor,
                staging: $staging,
                source: 'upload',
                originalName: implode(', ', array_keys($contents)),
                expectedVersion: $expectedVersion,
            );
        } catch (ValidationException $exception) {
            File::deleteDirectory($staging);

            throw ValidationException::withMessages($this->remapErrors($exception->errors(), 'assets'));
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);

            throw $exception;
        }
    }

    /**
     * @param  list<array{type: string, path: string, target?: string|null, content?: string|null}>  $operations
     */
    private function applyOperations(
        Project $project,
        User $actor,
        ?int $expectedVersion,
        array $operations,
        string $source,
        ?DeploymentFile $file = null,
        string $errorField = 'path',
    ): Deployment {
        $project->refresh();
        if ($expectedVersion !== null && $project->lock_version !== $expectedVersion) {
            throw StaleProjectException::forField('base_version');
        }

        $base = $project->workingDeployment;
        abort_unless($base instanceof Deployment, 404);

        // A file ID from another revision or another project is not actionable.
        // Checked after the version so an outdated client is told to reload
        // rather than being shown a confusing 404.
        if ($file !== null) {
            abort_unless($file->deployment_id === $base->id, 404);
        }

        try {
            $planned = $this->planOperations($base, $operations);

            $staging = $this->makeStagingDirectory();

            try {
                if (! File::copyDirectory($this->directory($project, $base), $staging)) {
                    throw ValidationException::withMessages(['path' => 'Revisi tidak dapat disiapkan.']);
                }

                $this->applyToStaging($staging, $planned);

                return $this->publishDirectory(
                    project: $project,
                    actor: $actor,
                    staging: $staging,
                    source: $source,
                    originalName: $planned[0]['target'],
                    expectedVersion: $expectedVersion,
                );
            } catch (\Throwable $exception) {
                File::deleteDirectory($staging);
                throw $exception;
            }
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->remapErrors($exception->errors(), $errorField));
        }
    }

    /**
     * Validate a whole batch against the resulting file set before writing.
     *
     * @param  list<array{type: string, path: string, target?: string|null, content?: string|null}>  $operations
     * @return list<array{type: string, from: string|null, target: string, content: string|null}>
     */
    private function planOperations(Deployment $base, array $operations): array
    {
        $existing = [];
        foreach ($base->files as $file) {
            $existing[mb_strtolower($file->path, 'UTF-8')] = $file->path;
        }

        $planned = [];
        $current = $existing;

        foreach ($operations as $index => $operation) {
            $type = $operation['type'];
            if (! in_array($type, ['create', 'rename', 'delete', 'edit'], true)) {
                throw ValidationException::withMessages(['operations' => 'Operasi ke-'.($index + 1).' tidak dikenal.']);
            }

            // No trimming: an absolute path must be rejected, not silently fixed.
            $path = str_replace('\\', '/', $operation['path']);
            $this->assertSafeRelativePath($path);

            $key = mb_strtolower($path, 'UTF-8');

            if ($type === 'create') {
                if (isset($current[$key])) {
                    throw ValidationException::withMessages(['path' => 'Path sudah ada atau berbenturan dengan nama file/folder.']);
                }

                $target = str_replace('\\', '/', (string) ($operation['target'] ?? $path));
                $this->assertSafeRelativePath($target);
                $this->assertNoPathConflict($current, $target, null);

                $content = (string) ($operation['content'] ?? '');
                $this->assertEditableContent($target, $content);
                $current[mb_strtolower($target, 'UTF-8')] = $target;
                $planned[] = ['type' => 'create', 'from' => null, 'target' => $target, 'content' => $content];

                continue;
            }

            if (! isset($current[$key])) {
                throw ValidationException::withMessages(['path' => "File {$path} tidak ditemukan pada revisi kerja."]);
            }
            $sourcePath = $current[$key];

            if ($type === 'delete') {
                unset($current[$key]);
                $planned[] = ['type' => 'delete', 'from' => $sourcePath, 'target' => $sourcePath, 'content' => null];

                continue;
            }

            if ($type === 'edit') {
                $content = (string) ($operation['content'] ?? '');
                $this->assertEditableContent($sourcePath, $content);
                $planned[] = ['type' => 'edit', 'from' => $sourcePath, 'target' => $sourcePath, 'content' => $content];

                continue;
            }

            $target = str_replace('\\', '/', (string) ($operation['target'] ?? ''));
            $this->assertSafeRelativePath($target);

            // A rename that does not actually change the path is a no-op that
            // would silently succeed on case-insensitive filesystems.
            if (mb_strtolower($target, 'UTF-8') === $key) {
                throw ValidationException::withMessages(['path' => 'Path sudah ada atau berbenturan dengan nama file/folder.']);
            }

            $this->assertNoPathConflict($current, $target, $sourcePath);

            unset($current[$key]);
            $current[mb_strtolower($target, 'UTF-8')] = $target;
            $planned[] = ['type' => 'rename', 'from' => $sourcePath, 'target' => $target, 'content' => null];
        }

        $paths = array_map(static fn (string $value): string => mb_strtolower($value, 'UTF-8'), array_values($current));
        if (! in_array('index.html', $paths, true) && ! in_array('index.htm', $paths, true)) {
            throw ValidationException::withMessages([
                'path' => 'Revisi harus tetap memiliki index.html atau index.htm di root.',
            ]);
        }

        return $planned;
    }

    /**
     * Reject a target that collides with a different existing path.
     *
     * An exact-case match on `$allowSelf` is a replacement of that same file and
     * is allowed; anything that only matches case-insensitively is a collision,
     * because the two names would be one file on a case-insensitive filesystem.
     *
     * @param  array<string, string>  $current  lowercased path => canonical path
     * @param  string  $field  the caller's form field, so the refusal lands on a field that is rendered
     */
    private function assertNoPathConflict(array $current, string $target, ?string $allowSelf, string $field = 'path'): void
    {
        $segments = explode('/', $target);

        foreach ($current as $lower => $canonical) {
            if ($canonical === $allowSelf) {
                continue;
            }

            $parts = explode('/', $canonical);
            foreach ($segments as $index => $segment) {
                if (! isset($parts[$index]) || mb_strtolower($segment, 'UTF-8') !== mb_strtolower($parts[$index], 'UTF-8')) {
                    break;
                }

                if ($segment !== $parts[$index] || $index === count($segments) - 1 || $index === count($parts) - 1) {
                    throw ValidationException::withMessages([$field => 'Path sudah ada atau berbenturan dengan nama file/folder.']);
                }
            }
        }
    }

    private function assertEditableContent(string $path, string $content): void
    {
        if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EDITABLE_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'path' => 'Gunakan ekstensi file teks: HTML, CSS, JS, JSON, SVG, XML, TXT, atau MD.',
            ]);
        }

        if (strlen($content) > self::MAX_EDIT_BYTES || ! $this->isText($content)) {
            throw ValidationException::withMessages([
                'content' => 'Isi file harus berupa teks UTF-8 dengan ukuran maksimal 2 MB.',
            ]);
        }
    }

    /**
     * @param  list<array{type: string, from: string|null, target: string, content: string|null}>  $planned
     */
    private function applyToStaging(string $staging, array $planned): void
    {
        foreach ($planned as $entry) {
            if ($entry['type'] === 'delete') {
                $absolute = $this->safeAbsolutePath($staging, $entry['target']);
                abort_unless(File::isFile($absolute), 404);
                if (! File::delete($absolute)) {
                    throw ValidationException::withMessages(['path' => 'File tidak dapat dihapus.']);
                }
                $this->pruneEmptyParents($staging, dirname($absolute));

                continue;
            }

            $target = $this->safeAbsolutePath($staging, $entry['target']);
            File::ensureDirectoryExists(dirname($target));

            if ($entry['type'] === 'rename') {
                $origin = $this->safeAbsolutePath($staging, (string) $entry['from']);
                abort_unless(File::isFile($origin), 404);
                if (! File::move($origin, $target)) {
                    throw ValidationException::withMessages(['path' => 'File tidak dapat dipindahkan.']);
                }
                $this->pruneEmptyParents($staging, dirname($origin));

                continue;
            }

            $content = (string) $entry['content'];
            if (File::put($target, $content) !== strlen($content)) {
                throw ValidationException::withMessages(['content' => 'File tidak dapat disimpan.']);
            }
        }
    }

    private function pruneEmptyParents(string $root, string $directory): void
    {
        while ($directory !== $root && File::isDirectory($directory) && File::isEmptyDirectory($directory)) {
            File::deleteDirectory($directory);
            $directory = dirname($directory);
        }
    }

    /**
     * Report a whole-revision failure against the field the caller's form owns.
     *
     * The upload path is the only one that naturally reports on `upload`, but
     * the form that triggered it is a file form, a batch form, or the editor.
     * Leaving the message on a field nothing renders made the refusal look like
     * a button that did nothing.
     *
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<string>>
     */
    private function remapErrors(array $errors, string $field): array
    {
        if (isset($errors['upload']) && ! isset($errors[$field])) {
            $errors[$field] = $errors['upload'];
            unset($errors['upload']);
        }

        return $errors;
    }

    public function deleteProjectFiles(Project $project): void
    {
        File::deleteDirectory(storage_path("app/private/sites/{$project->id}"));
    }

    /** The caller must delete the archive after sending it. */
    public function exportArchive(Project $project, Deployment $deployment): string
    {
        abort_unless($deployment->project_id === $project->id, 404);
        $files = $deployment->files()->orderBy('path')->get(['path']);
        abort_if($files->isEmpty(), 404);

        $directory = $this->directory($project, $deployment);
        $exports = storage_path('app/private/exports');
        File::ensureDirectoryExists($exports);
        $archive = tempnam($exports, 'deployment-');
        if ($archive === false) {
            throw new \RuntimeException('Arsip unduhan tidak dapat disiapkan.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($archive, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Arsip unduhan tidak dapat dibuka.');
            }

            try {
                foreach ($files as $file) {
                    $absolute = $this->safeAbsolutePath($directory, $file->path);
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

            clearstatcache(true, $archive);

            return $archive;
        } catch (\Throwable $exception) {
            File::delete($archive);

            throw $exception;
        }
    }

    public function directory(Project $project, Deployment $deployment): string
    {
        return storage_path("app/private/sites/{$project->id}/{$deployment->id}");
    }

    private function makeStagingDirectory(): string
    {
        $directory = storage_path('app/private/staging/'.Str::ulid());
        File::ensureDirectoryExists($directory);

        return $directory;
    }

    private function extractZip(string $archivePath, string $destination): void
    {
        $zip = new ZipArchive;
        $result = $zip->open($archivePath);

        if ($result !== true) {
            throw ValidationException::withMessages(['upload' => 'Arsip ZIP tidak dapat dibaca.']);
        }

        try {
            $entries = [];
            $seen = [];
            $directories = [];
            $totalSize = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw ValidationException::withMessages(['upload' => 'Daftar file ZIP tidak dapat dibaca.']);
                }

                $rawPath = $stat['name'];
                $path = str_replace('\\', '/', $rawPath);
                $isDirectory = str_ends_with($path, '/');
                if ($isDirectory) {
                    $path = substr($path, 0, -1);
                }

                $this->assertSafeRelativePath($path);

                $opsys = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && (($attributes >> 16) & 0xF000) === 0xA000) {
                    throw ValidationException::withMessages(['upload' => 'Arsip tidak boleh berisi symbolic link.']);
                }

                if (str_starts_with($path, '__MACOSX/') || str_ends_with($path, '/.DS_Store') || $path === '.DS_Store') {
                    continue;
                }

                $key = mb_strtolower($path, 'UTF-8');

                if (isset($seen[$key]) || (! $isDirectory && isset($directories[$key]))) {
                    throw ValidationException::withMessages(['upload' => "Arsip berisi path ganda atau konflik file/folder: {$path}."]);
                }

                $parent = $isDirectory ? $key : dirname($key);
                while ($parent !== '.') {
                    if (isset($seen[$parent])) {
                        throw ValidationException::withMessages(['upload' => "Arsip berisi konflik file/folder: {$path}."]);
                    }

                    $directories[$parent] = true;
                    $parent = dirname($parent);
                }

                if ($isDirectory) {
                    continue;
                }

                $seen[$key] = true;
                $size = (int) $stat['size'];
                $totalSize += $size;

                if (count($entries) + 1 > self::MAX_FILES) {
                    throw ValidationException::withMessages(['upload' => 'Arsip maksimal berisi 2.000 file.']);
                }

                if ($size < 0 || $totalSize > self::MAX_EXTRACTED_BYTES) {
                    throw ValidationException::withMessages(['upload' => 'Ukuran hasil ekstraksi maksimal 50 MB.']);
                }

                $entries[] = ['index' => $index, 'path' => $path, 'size' => $size];
            }

            $basePrefix = $this->basePrefix($entries);

            foreach ($entries as $entry) {
                if ($basePrefix !== '' && ! str_starts_with($entry['path'], $basePrefix)) {
                    throw ValidationException::withMessages([
                        'upload' => 'Jika index.html berada di dalam folder, semua file harus berada di folder yang sama.',
                    ]);
                }

                $relative = $basePrefix === '' ? $entry['path'] : substr($entry['path'], strlen($basePrefix));
                $target = $this->safeAbsolutePath($destination, $relative);
                File::ensureDirectoryExists(dirname($target));

                $input = $zip->getStreamIndex($entry['index']);
                if ($input === false) {
                    throw ValidationException::withMessages(['upload' => "File {$entry['path']} tidak dapat diekstrak."]);
                }

                $output = fopen($target, 'wb');
                if ($output === false) {
                    fclose($input);
                    throw ValidationException::withMessages(['upload' => 'Penyimpanan deployment tidak dapat ditulis.']);
                }

                try {
                    $written = stream_copy_to_stream($input, $output, $entry['size'] + 1);
                } finally {
                    fclose($input);
                    fclose($output);
                }

                if ($written === false || $written !== $entry['size']) {
                    throw ValidationException::withMessages(['upload' => "File {$entry['path']} rusak atau tidak lengkap."]);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  list<array{index: int, path: string, size: int}>  $entries
     */
    private function basePrefix(array $entries): string
    {
        $prefixes = [];
        foreach ($entries as $entry) {
            if (preg_match('#(^|/)index\.html?$#i', $entry['path']) === 1) {
                $parent = dirname($entry['path']);
                $prefixes[] = $parent === '.' ? '' : $parent.'/';
            }
        }

        $prefixes = array_values(array_unique($prefixes));
        usort($prefixes, static fn (string $left, string $right): int => strlen($left) <=> strlen($right));

        foreach ($prefixes as $prefix) {
            foreach ($entries as $entry) {
                if (! str_starts_with($entry['path'], $prefix)) {
                    continue 2;
                }
            }

            return $prefix;
        }

        throw ValidationException::withMessages([
            'upload' => 'ZIP harus memiliki index.html atau index.htm di root atau di dalam satu folder utama.',
        ]);
    }

    private function assertSafeRelativePath(string $path): void
    {
        if (! mb_check_encoding($path, 'UTF-8') || mb_strlen($path, 'UTF-8') > 512 || str_starts_with($path, '/')) {
            throw ValidationException::withMessages(['upload' => 'Arsip berisi path yang tidak aman.']);
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || mb_strlen($segment, 'UTF-8') > 255
                || preg_match('/[<>:"|?*\x00-\x1F\x7F]|[. ]$/u', $segment) === 1
                || preg_match('/^(?:CON|PRN|AUX|NUL|CLOCK\$|CONIN\$|CONOUT\$|COM[1-9¹²³]|LPT[1-9¹²³])$/iu', rtrim(explode('.', $segment, 2)[0], ' ')) === 1) {
                throw ValidationException::withMessages(['upload' => 'Arsip berisi path traversal atau path ambigu.']);
            }
        }
    }

    private function safeAbsolutePath(string $root, string $relative): string
    {
        $this->assertSafeRelativePath(str_replace('\\', '/', $relative));

        return $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function publishDirectory(
        Project $project,
        User $actor,
        string $staging,
        string $source,
        ?string $originalName,
        ?int $expectedVersion = null,
        ?string $note = null,
    ): Deployment {
        $manifest = $this->manifest($staging);
        [$manifest, $totalSize] = $this->assertManifestWithinLimits($manifest);

        return $this->commitManifest(
            project: $project,
            actor: $actor,
            staging: $staging,
            manifest: $manifest,
            totalSize: $totalSize,
            source: $source,
            originalName: $originalName,
            expectedVersion: $expectedVersion,
            note: $note,
        );
    }

    /**
     * Commit an already-reserved revision from its staging directory.
     */
    private function commitStaging(Deployment $deployment, Project $project, string $staging): Deployment
    {
        $manifest = $this->manifest($staging);
        [$manifest, $totalSize] = $this->assertManifestWithinLimits($manifest);

        return $this->commitManifest(
            project: $project,
            // The revision already carries its actor; passing it on lets the
            // commit apply the account ceiling to the reserved flow too.
            actor: $deployment->actor,
            staging: $staging,
            manifest: $manifest,
            totalSize: $totalSize,
            source: (string) $deployment->source,
            originalName: $deployment->original_name,
            expectedVersion: null,
            note: $deployment->note,
            reserved: $deployment,
        );
    }

    /**
     * @param  list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>  $manifest
     * @return array{0: list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>, 1: int}
     */
    private function assertManifestWithinLimits(array $manifest): array
    {
        $paths = array_map('strtolower', array_column($manifest, 'path'));
        if (! in_array('index.html', $paths, true) && ! in_array('index.htm', $paths, true)) {
            throw ValidationException::withMessages(['upload' => 'Deployment harus memiliki index.html atau index.htm.']);
        }

        $totalSize = array_sum(array_column($manifest, 'size'));

        if (count($manifest) > self::MAX_FILES || $totalSize > self::MAX_EXTRACTED_BYTES) {
            throw ValidationException::withMessages(['upload' => 'Deployment melampaui batas 2.000 file atau 50 MB.']);
        }

        return [$manifest, $totalSize];
    }

    /**
     * @param  list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>  $manifest
     */
    private function commitManifest(
        Project $project,
        ?User $actor,
        string $staging,
        array $manifest,
        int $totalSize,
        string $source,
        ?string $originalName,
        ?int $expectedVersion,
        ?string $note,
        ?Deployment $reserved = null,
    ): Deployment {
        $finalDirectory = null;
        $moved = false;

        try {
            return DB::transaction(function () use (
                $project,
                $actor,
                $staging,
                $source,
                $originalName,
                $manifest,
                $totalSize,
                $expectedVersion,
                $note,
                $reserved,
                &$finalDirectory,
                &$moved,
            ): Deployment {
                $current = Project::whereKey($project->id)->lockForUpdate()->first();
                if (! $current instanceof Project) {
                    abort(404);
                }

                /*
                 * A retried job can enter while the first attempt is still in
                 * flight, and the project lock serialises the two attempts, so
                 * the loser arrives here after the winner has committed. Without
                 * this check the loser tried to move its staging directory onto
                 * the winner's, failed, and then deleted it in the handler
                 * below — destroying a revision the database still reported as
                 * ready and the project still served.
                 */
                if ($reserved !== null) {
                    $locked = Deployment::whereKey($reserved->id)->lockForUpdate()->first();
                    if (! $locked instanceof Deployment) {
                        abort(404);
                    }

                    if ($locked->isReady()) {
                        return $locked->load('files');
                    }

                    $reserved = $locked;
                }

                if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
                    throw StaleProjectException::forField('base_version');
                }

                /*
                 * Every path that produces a revision funnels through here, so
                 * this is the one place that can guarantee the account ceiling.
                 * The check lives inside the transaction, and the account row is
                 * locked first: a check outside the transaction would let two
                 * concurrent requests both observe the same free space.
                 *
                 * Space already held by this revision's own reservation is not
                 * charged twice.
                 */
                if ($project->user !== null) {
                    User::whereKey($project->user_id)->lockForUpdate()->first();

                    app(StorageQuotaService::class)->assertCapacity(
                        $project->user,
                        max(0, $totalSize - (int) ($reserved->reserved_size ?? 0)),
                    );
                }

                $deployment = $reserved ?? $project->deployments()->create([
                    'actor_id' => $actor?->id,
                    'source' => $source,
                    'original_name' => $originalName,
                    'file_count' => count($manifest),
                    'total_size' => $totalSize,
                    'status' => Deployment::STATUS_READY,
                    'published_at' => now(),
                    'note' => $note,
                ]);

                $finalDirectory = $this->directory($project, $deployment);
                File::ensureDirectoryExists(dirname($finalDirectory));

                // Never move onto a directory that already holds this
                // revision's files: `moveDirectory` would fail, and the failure
                // path below would then remove content this invocation did not
                // create.
                if (File::isDirectory($finalDirectory) && File::allFiles($finalDirectory) !== []) {
                    throw ValidationException::withMessages([
                        'upload' => 'Revisi ini sudah memiliki berkas. Muat ulang halaman sebelum mencoba lagi.',
                    ]);
                }

                if (! File::moveDirectory($staging, $finalDirectory)) {
                    throw ValidationException::withMessages(['upload' => 'Deployment tidak dapat dipublikasikan.']);
                }

                $moved = true;

                $deployment->files()->createMany($manifest);
                $deployment->forceFill([
                    'file_count' => count($manifest),
                    'total_size' => $totalSize,
                    'reserved_size' => 0,
                    'status' => Deployment::STATUS_READY,
                    'failure_reason' => null,
                    'heartbeat_at' => null,
                ])->save();

                $updated = Project::whereKey($project->id)
                    ->where('lock_version', $current->lock_version)
                    ->update([
                        'working_deployment_id' => $deployment->id,
                        'lock_version' => $current->lock_version + 1,
                    ]);

                if ($updated !== 1) {
                    throw StaleProjectException::forField('base_version');
                }

                $project->refresh();

                /*
                 * The activity centre advertises a record of the actions that
                 * change a project, and every revision-producing path funnels
                 * through here, so this is the one place that can cover them
                 * all without a second, easily-forgotten call site. It is
                 * written inside the transaction: a revision that lost the
                 * version race must not leave a trace.
                 */
                ActivityEvent::create([
                    'project_id' => $project->id,
                    'actor_id' => $actor?->id,
                    'action' => 'revision',
                    'details' => [
                        'deployment_id' => $deployment->id,
                        'source' => $deployment->source,
                        'file_count' => count($manifest),
                        'total_size' => $totalSize,
                    ],
                ]);

                return $deployment->load('files');
            });
        } catch (\Throwable $exception) {
            // Only remove what this invocation put there. Deleting on any
            // failure is what turned a rejected retry into data loss.
            if ($moved && $finalDirectory !== null) {
                File::deleteDirectory($finalDirectory);
            }

            throw $exception;
        }
    }

    /**
     * @return list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>
     */
    private function manifest(string $directory): array
    {
        $manifest = [];

        foreach (File::allFiles($directory) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $size = $file->getSize();
            if ($size === false) {
                throw ValidationException::withMessages(['upload' => "Ukuran file {$relative} tidak dapat dibaca."]);
            }
            $extension = strtolower($file->getExtension());
            $hash = hash_file('sha256', $file->getPathname());
            if ($hash === false) {
                throw ValidationException::withMessages(['upload' => "File {$relative} tidak dapat dibaca."]);
            }

            $manifest[] = [
                'path' => $relative,
                'mime_type' => self::MIME_TYPES[$extension] ?? (File::mimeType($file->getPathname()) ?: 'application/octet-stream'),
                'size' => $size,
                'sha256' => $hash,
                'editable' => $size <= self::MAX_EDIT_BYTES
                    && in_array($extension, self::EDITABLE_EXTENSIONS, true)
                    && $this->isText(File::get($file->getPathname())),
            ];
        }

        return $manifest;
    }

    /**
     * Copy an existing deployment into a brand new immutable snapshot.
     *
     * With `$paths === null` the whole snapshot is copied. Otherwise only the
     * listed paths are taken from the source and merged over the current
     * working copy, so restoring one file never discards other work.
     *
     * @param  list<string>|null  $paths
     */
    public function snapshotDeployment(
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

        $staging = $this->makeStagingDirectory();

        try {
            // The bytes always come from the project that owns the snapshot.
            $from = $this->directory($sourceProject, $source);

            if ($paths === null) {
                if (! File::copyDirectory($from, $staging)) {
                    throw ValidationException::withMessages(['restore' => 'Snapshot tidak dapat disiapkan.']);
                }
            } else {
                abort_unless($sameProject, 404);

                $base = $project->workingDeployment;
                $current = [];

                if ($base !== null) {
                    foreach ($base->files as $file) {
                        $current[mb_strtolower($file->path, 'UTF-8')] = $file->path;
                    }

                    if (! File::copyDirectory($this->directory($project, $base), $staging)) {
                        throw ValidationException::withMessages(['restore' => 'Ruang kerja tidak dapat disiapkan.']);
                    }
                }

                foreach ($paths as $path) {
                    // No trimming: an absolute path must be rejected, not
                    // silently reinterpreted as a relative one.
                    $normalized = str_replace('\\', '/', (string) $path);

                    if (str_starts_with($normalized, '/')) {
                        throw ValidationException::withMessages([
                            'restore' => "Path {$normalized} harus relatif terhadap root snapshot.",
                        ]);
                    }

                    $this->assertSafeRelativePath($normalized);

                    // Copying onto a path that only differs in case would merge
                    // two files into one on a case-insensitive filesystem, and
                    // the revision would then be reported as containing a path
                    // it does not have.
                    $this->assertNoPathConflict($current, $normalized, $normalized, 'restore');

                    $origin = $this->safeAbsolutePath($from, $normalized);
                    if (! File::isFile($origin)) {
                        throw ValidationException::withMessages([
                            'restore' => "File {$normalized} tidak ada pada deployment sumber.",
                        ]);
                    }

                    $target = $this->safeAbsolutePath($staging, $normalized);
                    File::ensureDirectoryExists(dirname($target));
                    if (! File::copy($origin, $target)) {
                        throw ValidationException::withMessages(['restore' => "File {$normalized} tidak dapat dipulihkan."]);
                    }

                    $current[mb_strtolower($normalized, 'UTF-8')] = $normalized;
                }
            }

            return $this->publishDirectory(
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
     * Publish an already-prepared staging directory.
     *
     * Used by flows that build the file set themselves (backup import) instead
     * of starting from an existing deployment.
     */
    public function publishStagedSnapshot(
        Project $project,
        User $actor,
        string $staging,
        string $source,
        ?string $originalName,
        ?string $note = null,
    ): Deployment {
        return $this->publishDirectory(
            project: $project,
            actor: $actor,
            staging: $staging,
            source: $source,
            originalName: $originalName,
            note: $note,
        );
    }

    private function isText(string $content): bool
    {
        return mb_check_encoding($content, 'UTF-8')
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content) === 0;
    }
}
