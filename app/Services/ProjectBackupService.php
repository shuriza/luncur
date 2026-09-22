<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Portable project backup.
 *
 * The archive carries the snapshot files, a manifest, and the serving
 * configuration needed to reproduce the site. It deliberately excludes tokens,
 * share links, sessions, and credentials: importing a backup must never grant
 * access or restore a secret.
 *
 * Import treats the archive as untrusted input. Paths, sizes, hashes, and the
 * format version are all re-validated, and the result is a new draft owned by
 * the importing user.
 */
class ProjectBackupService
{
    public const FORMAT_VERSION = '1';

    public function __construct(
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
    ) {}

    /**
     * Build a backup archive of one deployment and return its temporary path.
     * The caller must delete the file after sending it.
     */
    public function export(Project $project, Deployment $deployment): string
    {
        abort_unless($deployment->project_id === $project->id, 404);

        $directory = storage_path('app/private/backups');
        File::ensureDirectoryExists($directory);
        $archive = tempnam($directory, 'project-backup-');

        if ($archive === false) {
            throw new \RuntimeException('Berkas cadangan tidak dapat disiapkan.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($archive, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Berkas cadangan tidak dapat dibuka.');
            }

            try {
                $manifest = [
                    'format_version' => self::FORMAT_VERSION,
                    'exported_at' => now()->toIso8601String(),
                    'project' => [
                        'name' => $project->name,
                        'slug' => $project->slug,
                    ],
                    'deployment' => [
                        'id' => $deployment->id,
                        'source' => $deployment->source,
                        'file_count' => $deployment->file_count,
                        'total_size' => $deployment->total_size,
                        'published_at' => $deployment->published_at->toIso8601String(),
                    ],
                    'configuration' => $project->servingConfiguration(),
                    'files' => [],
                ];

                foreach ($deployment->files()->orderBy('path')->get() as $file) {
                    $absolute = $this->deployments->directory($project, $deployment)
                        .DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file->path);

                    if (! File::isFile($absolute)) {
                        throw new \RuntimeException("File {$file->path} hilang dari penyimpanan.");
                    }

                    $zip->addFile($absolute, 'files/'.$file->path);
                    $manifest['files'][] = [
                        'path' => $file->path,
                        'size' => $file->size,
                        'sha256' => $file->sha256,
                        'mime_type' => $file->mime_type,
                    ];
                }

                $zip->addFromString(
                    'luncur-backup.json',
                    json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
                );
            } finally {
                if (! $zip->close()) {
                    throw new \RuntimeException('Berkas cadangan tidak dapat diselesaikan.');
                }
            }

            return $archive;
        } catch (\Throwable $exception) {
            File::delete($archive);

            throw $exception;
        }
    }

    /**
     * Import a backup as a new draft project for the importing user.
     */
    public function import(User $owner, UploadedFile $upload): Project
    {
        $extracted = $this->extract($upload);
        $manifest = $this->readManifest($extracted);

        $project = $this->projects->create(
            owner: $owner,
            name: (string) ($manifest['project']['name'] ?? 'Proyek impor'),
            slug: null,
            // The archive carries the serving configuration, so an imported
            // site resumes with the routing and 404 document it was exported
            // with instead of silently reverting to the installation default.
            configuration: $this->importedConfiguration($manifest),
        );

        $staging = $this->stagingDirectory();

        try {
            $verified = [];
            foreach ($manifest['files'] as $entry) {
                $path = $this->safePath((string) $entry['path']);
                $source = $extracted.DIRECTORY_SEPARATOR.'files'.DIRECTORY_SEPARATOR
                    .str_replace('/', DIRECTORY_SEPARATOR, $path);

                if (! File::isFile($source)) {
                    throw ValidationException::withMessages([
                        'backup' => "Cadangan tidak lengkap: {$path} tidak ditemukan.",
                    ]);
                }

                $bytes = File::get($source);
                if (strlen($bytes) !== (int) $entry['size']
                    || hash('sha256', $bytes) !== (string) $entry['sha256']) {
                    throw ValidationException::withMessages([
                        'backup' => "Isi {$path} tidak cocok dengan manifest cadangan.",
                    ]);
                }

                $target = $staging.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
                File::ensureDirectoryExists(dirname($target));
                File::put($target, $bytes);
                $verified[$path] = $bytes;
            }

            if ($verified === []) {
                throw ValidationException::withMessages(['backup' => 'Cadangan tidak berisi file apa pun.']);
            }

            $this->deployments->publishStagedSnapshot(
                project: $project,
                actor: $owner,
                staging: $staging,
                source: 'restore',
                originalName: 'cadangan-'.basename($upload->getClientOriginalName()),
                note: 'Dipulihkan dari berkas cadangan portabel.',
            );

            return $project->refresh();
        } catch (\Throwable $exception) {
            File::deleteDirectory($staging);
            $this->projects->purge($project);

            throw $exception;
        } finally {
            File::deleteDirectory($extracted);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $root): array
    {
        $path = $root.DIRECTORY_SEPARATOR.'luncur-backup.json';
        if (! File::isFile($path)) {
            throw ValidationException::withMessages([
                'backup' => 'Cadangan tidak memiliki manifest Luncur.',
            ]);
        }

        try {
            $manifest = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['backup' => 'Manifest cadangan rusak.']);
        }

        if (! is_array($manifest)) {
            throw ValidationException::withMessages(['backup' => 'Manifest cadangan tidak valid.']);
        }

        if (($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw ValidationException::withMessages([
                'backup' => 'Versi format cadangan tidak didukung oleh Luncur saat ini.',
            ]);
        }

        $files = $manifest['files'] ?? null;
        if (! is_array($files) || $files === []) {
            throw ValidationException::withMessages(['backup' => 'Manifest cadangan tidak berisi daftar file.']);
        }

        foreach ($files as $entry) {
            if (! is_array($entry)
                || ! is_string($entry['path'] ?? null)
                || ! is_int($entry['size'] ?? null)
                || ! is_string($entry['sha256'] ?? null)) {
                throw ValidationException::withMessages(['backup' => 'Entri manifest cadangan tidak valid.']);
            }
        }

        /** @var array<string, mixed> $manifest */
        return $manifest;
    }

    /**
     * Read the serving configuration out of an untrusted manifest.
     *
     * The archive is user input, so only the two known keys are honoured and
     * only with values the release service would itself accept. Anything else
     * falls back to the installation default rather than failing the import:
     * the files are the payload, the configuration is a preference.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{routing: string, not_found: string|null}
     */
    private function importedConfiguration(array $manifest): array
    {
        /** @var array{routing?: string, not_found?: string|null}|null $configuration */
        $configuration = is_array($manifest['configuration'] ?? null) ? $manifest['configuration'] : null;

        if ($configuration === null) {
            /** @var array{routing: string, not_found: string|null} $default */
            $default = config('luncur.default_configuration');

            return $default;
        }

        $routing = ($configuration['routing'] ?? null) === 'spa' ? 'spa' : 'static';
        $notFound = $configuration['not_found'] ?? null;

        return [
            'routing' => $routing,
            'not_found' => is_string($notFound) && $notFound !== '' ? ltrim($notFound, '/') : null,
        ];
    }

    private function extract(UploadedFile $upload): string
    {
        $directory = $this->stagingDirectory();
        $zip = new ZipArchive;

        if ($zip->open($upload->getRealPath()) !== true) {
            File::deleteDirectory($directory);

            throw ValidationException::withMessages(['backup' => 'Berkas cadangan tidak dapat dibaca.']);
        }

        try {
            $declared = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw ValidationException::withMessages(['backup' => 'Daftar isi cadangan tidak dapat dibaca.']);
                }

                $name = str_replace('\\', '/', $stat['name']);
                $this->safePath(rtrim($name, '/'));
                $declared += max(0, (int) $stat['size']);
            }

            /*
             * An archive's central directory states how large its contents are
             * but is not obliged to be truthful, so this is only a first gate.
             * The real guard is the free-space check below: extraction must not
             * be able to fill the disk before the file count and byte limits in
             * the deployment manifest are ever consulted.
             */
            if ($declared > SiteDeploymentService::MAX_EXTRACTED_BYTES || ! $this->hasRoomFor($declared)) {
                throw ValidationException::withMessages([
                    'backup' => 'Cadangan terlalu besar untuk dipulihkan pada server ini.',
                ]);
            }

            if (! $zip->extractTo($directory)) {
                throw ValidationException::withMessages(['backup' => 'Cadangan tidak dapat diekstrak.']);
            }

            if ($this->extractedBytes($directory) > SiteDeploymentService::MAX_EXTRACTED_BYTES) {
                throw ValidationException::withMessages([
                    'backup' => 'Isi cadangan melampaui batas 50 MB.',
                ]);
            }
        } catch (\Throwable $exception) {
            // A rejected archive must not leave its partial contents behind:
            // the caller only cleans up after a successful extraction.
            File::deleteDirectory($directory);

            throw $exception;
        } finally {
            $zip->close();
        }

        return $directory;
    }

    /**
     * Measured after extraction, because the declared sizes cannot be trusted.
     */
    private function extractedBytes(string $directory): int
    {
        $total = 0;

        foreach (File::allFiles($directory) as $file) {
            $total += (int) $file->getSize();
        }

        return $total;
    }

    private function safePath(string $path): string
    {
        $normalized = trim(str_replace('\\', '/', $path), '/');

        if ($normalized === '' || mb_check_encoding($normalized, 'UTF-8') === false
            || mb_strlen($normalized, 'UTF-8') > 512 || str_starts_with($path, '/')) {
            throw ValidationException::withMessages(['backup' => 'Cadangan berisi path yang tidak aman.']);
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || mb_strlen($segment, 'UTF-8') > 255
                || preg_match('/[<>:"|?*\x00-\x1F\x7F]|[. ]$/u', $segment) === 1) {
                throw ValidationException::withMessages(['backup' => 'Cadangan berisi path yang tidak aman.']);
            }
        }

        return $normalized;
    }

    private function stagingDirectory(): string
    {
        $directory = storage_path('app/private/staging/'.Str::ulid());
        File::ensureDirectoryExists($directory);

        return $directory;
    }

    /**
     * Free-space guard used before extracting a backup.
     */
    public function hasRoomFor(int $bytes): bool
    {
        $root = Storage::disk('local')->path('');
        $free = @disk_free_space($root);

        if (! is_float($free)) {
            return true;
        }

        return $free > $bytes * 3;
    }
}
