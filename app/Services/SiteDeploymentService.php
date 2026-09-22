<?php

namespace App\Services;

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

    public function deployUpload(Project $project, User $actor, UploadedFile $upload): Deployment
    {
        if ($upload->getSize() > self::MAX_UPLOAD_BYTES) {
            throw ValidationException::withMessages(['upload' => 'Ukuran upload maksimal 15 MB.']);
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

            return $this->publishDirectory(
                project: $project,
                actor: $actor,
                staging: $staging,
                source: 'upload',
                originalName: $upload->getClientOriginalName(),
            );
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);

            throw $exception;
        }
    }

    public function deployEdit(
        Project $project,
        Deployment $base,
        User $actor,
        DeploymentFile $file,
        string $content,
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
            );
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);

            throw $exception;
        }
    }

    public function rollback(Project $project, Deployment $deployment): void
    {
        if ($deployment->project_id !== $project->id) {
            abort(404);
        }

        $project->update(['current_deployment_id' => $deployment->id]);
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

                $rawPath = $stat['name'] ?? '';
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
                $size = (int) ($stat['size'] ?? 0);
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
    ): Deployment {
        $manifest = $this->manifest($staging);
        $paths = array_map('strtolower', array_column($manifest, 'path'));
        if (! in_array('index.html', $paths, true) && ! in_array('index.htm', $paths, true)) {
            throw ValidationException::withMessages(['upload' => 'Deployment harus memiliki index.html atau index.htm.']);
        }

        $totalSize = array_sum(array_column($manifest, 'size'));

        if (count($manifest) > self::MAX_FILES || $totalSize > self::MAX_EXTRACTED_BYTES) {
            throw ValidationException::withMessages(['upload' => 'Deployment melampaui batas 2.000 file atau 50 MB.']);
        }

        $finalDirectory = null;

        try {
            return DB::transaction(function () use (
                $project,
                $actor,
                $staging,
                $source,
                $originalName,
                $manifest,
                $totalSize,
                &$finalDirectory,
            ): Deployment {
                $deployment = $project->deployments()->create([
                    'actor_id' => $actor->id,
                    'source' => $source,
                    'original_name' => $originalName,
                    'file_count' => count($manifest),
                    'total_size' => $totalSize,
                    'published_at' => now(),
                ]);

                $finalDirectory = $this->directory($project, $deployment);
                File::ensureDirectoryExists(dirname($finalDirectory));

                if (! File::moveDirectory($staging, $finalDirectory)) {
                    throw ValidationException::withMessages(['upload' => 'Deployment tidak dapat dipublikasikan.']);
                }

                $deployment->files()->createMany($manifest);
                $project->update(['current_deployment_id' => $deployment->id]);

                return $deployment->load('files');
            });
        } catch (\Throwable $exception) {
            if ($finalDirectory !== null) {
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
            $extension = strtolower($file->getExtension());

            $manifest[] = [
                'path' => $relative,
                'mime_type' => self::MIME_TYPES[$extension] ?? (File::mimeType($file->getPathname()) ?: 'application/octet-stream'),
                'size' => $size,
                'sha256' => hash_file('sha256', $file->getPathname()),
                'editable' => $size <= self::MAX_EDIT_BYTES
                    && in_array($extension, self::EDITABLE_EXTENSIONS, true)
                    && $this->isText(File::get($file->getPathname())),
            ];
        }

        return $manifest;
    }

    private function isText(string $content): bool
    {
        return mb_check_encoding($content, 'UTF-8')
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content) === 0;
    }
}
