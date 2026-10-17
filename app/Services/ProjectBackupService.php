<?php

namespace App\Services;

use App\Concerns\ValidatesArchivePaths;
use App\Contracts\StorageCapacity;
use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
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
    use ValidatesArchivePaths;

    public const FORMAT_VERSION = '1';

    public function __construct(
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
        private StorageCapacity $capacity,
    ) {}

    /**
     * Build a local backup archive and return its path.
     *
     * The archive is always assembled from a local workspace, then the caller
     * can download and delete it. Durable content comes from ContentStore, which
     * has the same stream API on local and object disks.
     */
    public function export(Project $project, Deployment $deployment): string
    {
        abort_unless($deployment->project_id === $project->id, 404);

        $workspace = app(LocalWorkspace::class);
        $archive = $workspace->makeTemporaryFile(StorageAreas::BACKUPS, 'project-backup-');
        $directory = $workspace->makeDirectory(StorageAreas::STAGING);

        try {
            if (! app(ContentStore::class)->materializePrefix(
                app(DeploymentCommitter::class)->prefix($project, $deployment),
                $directory,
            )) {
                throw new \RuntimeException('Deployment tidak dapat dibaca dari penyimpanan.');
            }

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
                    $absolute = $directory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file->path);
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
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * Import a backup as a new draft project for the importing user.
     */
    public function import(User $owner, UploadedFile $upload): Project
    {
        $zip = new ZipArchive;
        if ($zip->open($upload->getRealPath()) !== true) {
            throw ValidationException::withMessages(['backup' => 'Berkas cadangan tidak dapat dibaca.']);
        }

        try {
            $manifest = $this->readManifest($zip);
            $configuration = $this->importedConfiguration($manifest);
        } catch (\Throwable $exception) {
            $zip->close();

            throw $exception;
        }

        $project = $this->projects->create(
            owner: $owner,
            name: (string) ($manifest['project']['name'] ?? 'Proyek impor'),
            slug: null,
            // The archive carries the serving configuration, so an imported
            // site resumes with the routing and 404 document it was exported
            // with instead of silently reverting to the installation default.
            configuration: $configuration,
        );

        $staging = $this->stagingDirectory();

        try {
            $verified = [];
            foreach ($manifest['files'] as $entry) {
                $path = $this->safePath((string) $entry['path']);
                $source = 'files/'.$path;

                $bytes = $zip->getFromName($source);

                if (! is_string($bytes)) {
                    throw ValidationException::withMessages([
                        'backup' => "Cadangan tidak lengkap: {$path} tidak ditemukan.",
                    ]);
                }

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
            // A rejected import must not leave a creation event behind: the
            // project is purged, the row would survive as a project-less event,
            // and the feed would report an import that never happened.
            ActivityEvent::query()->where('project_id', $project->id)->delete();
            $this->projects->purge($project);

            throw $exception;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(ZipArchive $zip): array
    {
        $raw = $zip->getFromName('luncur-backup.json');

        if (! is_string($raw)) {
            throw ValidationException::withMessages([
                'backup' => 'Cadangan tidak memiliki manifest Luncur.',
            ]);
        }

        try {
            $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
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

        /*
         * The manifest decides which paths get written, so it has to satisfy the
         * same rule the deployment importer applies to an archive: no path a
         * different platform would refuse, no duplicate entry, and no entry that
         * is simultaneously a file and a directory. Without the last two, `a`
         * and `a/b` would be written in whatever order the manifest lists them
         * and fail as a raw filesystem error instead of a validation message.
         */
        $this->assertManifestPathsAreUnambiguous($files);

        /*
         * The archive's central directory states how large its contents are but
         * is not obliged to be truthful, and the bytes are now read straight out
         * of the archive rather than unpacked to a temporary tree, so this is
         * the only place the ceiling can be applied before work begins. The
         * per-entry size and hash checks below are what make the declared
         * figures trustworthy for the files that are actually written.
         */
        $declared = 0;
        foreach ($files as $entry) {
            /** @var array{path: string, size: int} $entry */
            $declared += max(0, (int) $entry['size']);
        }

        if ($declared > SiteDeploymentService::MAX_EXTRACTED_BYTES || ! $this->hasRoomFor($declared)) {
            throw ValidationException::withMessages([
                'backup' => 'Cadangan terlalu besar untuk dipulihkan pada server ini.',
            ]);
        }

        /** @var array<string, mixed> $manifest */
        return $manifest;
    }

    /**
     * @param  array<int, mixed>  $files
     */
    private function assertManifestPathsAreUnambiguous(array $files): void
    {
        $seen = [];
        $directories = [];

        foreach ($files as $entry) {
            /** @var array{path: string} $entry */
            $path = $this->safePath($entry['path']);
            $key = mb_strtolower($path, 'UTF-8');

            if (isset($seen[$key]) || isset($directories[$key])) {
                throw ValidationException::withMessages([
                    'backup' => "Cadangan berisi path ganda atau konflik file/folder: {$path}.",
                ]);
            }

            $seen[$key] = true;
            $segments = explode('/', $path);
            array_pop($segments);

            $prefix = '';
            foreach ($segments as $segment) {
                $prefix = $prefix === '' ? $segment : $prefix.'/'.$segment;
                $lower = mb_strtolower($prefix, 'UTF-8');

                if (isset($seen[$lower])) {
                    throw ValidationException::withMessages([
                        'backup' => "Cadangan berisi path ganda atau konflik file/folder: {$path}.",
                    ]);
                }

                $directories[$lower] = true;
            }
        }
    }

    /**
     * Read the serving configuration out of an untrusted manifest.
     *
     * Routing preferences tolerate older archives. Redirects must pass the
     * same safety checks as publication before any project is created.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{routing: string, not_found: string|null, redirects?: list<array{from: string, to: string, status: int}>}
     */
    private function importedConfiguration(array $manifest): array
    {
        /** @var array{routing?: string, not_found?: string|null, redirects?: mixed}|null $configuration */
        $configuration = is_array($manifest['configuration'] ?? null) ? $manifest['configuration'] : null;

        if ($configuration === null) {
            /** @var array{routing: string, not_found: string|null} $default */
            $default = config('luncur.default_configuration');

            return $default;
        }

        $routing = ($configuration['routing'] ?? null) === 'spa' ? 'spa' : 'static';
        $notFound = $configuration['not_found'] ?? null;

        // An inherited 404 document is a preference, not the payload: carrying
        // over a path the archive does not contain would leave the new draft
        // pointing at a document that does not exist.
        if (is_string($notFound) && $notFound !== '' && ! $this->manifestContains($manifest, $notFound)) {
            $notFound = null;
        }

        return [
            'routing' => $routing,
            'not_found' => is_string($notFound) && $notFound !== '' ? ltrim($notFound, '/') : null,
            'redirects' => app(RedirectRules::class)->normalize($configuration['redirects'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function manifestContains(array $manifest, string $path): bool
    {
        $needle = mb_strtolower(ltrim(str_replace('\\', '/', $path), '/'), 'UTF-8');

        /** @var array<int, array{path: string}> $files */
        $files = $manifest['files'];

        foreach ($files as $entry) {
            if (mb_strtolower($entry['path'], 'UTF-8') === $needle) {
                return true;
            }
        }

        return false;
    }

    private function safePath(string $path): string
    {
        return $this->assertSafeArchivePath(
            path: $path,
            field: 'backup',
            unsafeMessage: 'Cadangan berisi path yang tidak aman.',
            ambiguousMessage: 'Cadangan berisi path yang tidak aman.',
        );
    }

    private function stagingDirectory(): string
    {
        return app(LocalWorkspace::class)->makeDirectory(StorageAreas::STAGING);
    }

    /**
     * Free-space guard used before extracting a backup.
     */
    public function hasRoomFor(int $bytes): bool
    {
        $free = $this->capacity->freeBytes();

        // An unknown answer is not a full store: refusing an upload on a guess
        // is worse than accepting one and failing loudly if it really overflows.
        if ($free === null) {
            return true;
        }

        return $free > $bytes * 3;
    }
}
