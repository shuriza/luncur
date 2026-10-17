<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

/**
 * Storage API for immutable site content and parked uploads.
 *
 * Callers deal in stable object keys and streams. Only this class knows that a
 * local disk can publish a prepared directory with an atomic move; an object
 * disk receives the same files one stream at a time and is cleaned by prefix if
 * a transaction fails after a partial upload.
 */
final class ContentStore
{
    public function disk(): FilesystemAdapter
    {
        return ContentDisk::disk();
    }

    public function deploymentPrefix(int|string $projectId, int|string $deploymentId): string
    {
        return StorageAreas::prefix(StorageAreas::SITES)."/{$projectId}/{$deploymentId}";
    }

    public function projectPrefix(int|string $projectId): string
    {
        return StorageAreas::prefix(StorageAreas::SITES)."/{$projectId}";
    }

    public function incomingPrefix(): string
    {
        return 'deployments/'.StorageAreas::prefix(StorageAreas::INCOMING);
    }

    public function fileKey(string $prefix, string $relativePath): string
    {
        $prefix = trim(str_replace('\\', '/', $prefix), '/');
        $relativePath = str_replace('\\', '/', $relativePath);

        if ($relativePath === '' || str_starts_with($relativePath, '/')) {
            throw new InvalidArgumentException('Path objek harus relatif dan tidak boleh kosong.');
        }

        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Path objek tidak aman.');
            }
        }

        if ($prefix !== '') {
            foreach (explode('/', $prefix) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    throw new InvalidArgumentException('Prefix objek tidak aman.');
                }
            }
        }

        return $prefix === '' ? $relativePath : $prefix.'/'.$relativePath;
    }

    /**
     * @return list<string>
     */
    public function files(string $prefix = ''): array
    {
        return array_values($this->disk()->allFiles(trim($prefix, '/')));
    }

    public function hasFiles(string $prefix): bool
    {
        return $this->files($prefix) !== [];
    }

    public function exists(string $key): bool
    {
        return $this->disk()->exists($key);
    }

    public function read(string $key): ?string
    {
        if (! $this->exists($key)) {
            return null;
        }

        $contents = $this->disk()->get($key);

        return is_string($contents) ? $contents : null;
    }

    public function readRequired(string $key): string
    {
        $contents = $this->read($key);
        if ($contents === null) {
            throw new RuntimeException("Objek {$key} tidak ditemukan.");
        }

        return $contents;
    }

    public function deleteKey(string $key): void
    {
        $this->disk()->delete($key);
    }

    public function deletePrefix(string $prefix): void
    {
        $prefix = $this->normalizePrefix($prefix);
        if (ContentDisk::isLocal()) {
            $directory = $this->disk()->path($prefix);
            if (File::isDirectory($directory)) {
                File::deleteDirectory($directory);
            }

            return;
        }

        $files = $this->files($prefix);
        if ($files !== []) {
            $this->disk()->delete($files);
        }

        $this->disk()->deleteDirectory($prefix);
    }

    public function write(string $key, string $contents): void
    {
        if (! $this->disk()->put($key, $contents)) {
            throw new RuntimeException("Objek {$key} tidak dapat ditulis.");
        }
    }

    public function writeUpload(string $key, UploadedFile $upload): void
    {
        $path = $upload->getRealPath();
        if (! is_string($path)) {
            throw new RuntimeException("Unggahan {$key} tidak memiliki berkas sementara.");
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException("Unggahan {$key} tidak dapat dibaca.");
        }

        try {
            if (! $this->disk()->writeStream($key, $stream)) {
                throw new RuntimeException("Unggahan {$key} tidak dapat diparkir.");
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Publish a local workspace under a previously unused prefix.
     *
     * The workspace is consumed on both drivers: a local disk moves the
     * directory, an object disk uploads its streams and then removes it. Every
     * caller relies on that, because they only clean up the workspace on the
     * failure path — leaving it behind would accumulate a full copy of the site
     * for every deploy, edit, restore, and import.
     */
    public function publishWorkspace(string $workspace, string $prefix): void
    {
        $prefix = $this->normalizePrefix($prefix);

        if (ContentDisk::isLocal()) {
            $destination = $this->disk()->path($prefix);
            if (File::isDirectory($destination)) {
                File::deleteDirectory($destination);
            }

            File::ensureDirectoryExists(dirname($destination));
            if (! File::moveDirectory($workspace, $destination)) {
                throw new RuntimeException('Deployment tidak dapat dipublikasikan.');
            }

            return;
        }

        try {
            $published = false;
            foreach (File::allFiles($workspace) as $file) {
                $relative = str_replace('\\', '/', $file->getRelativePathname());
                $key = $this->fileKey($prefix, $relative);
                $stream = fopen($file->getPathname(), 'rb');
                if ($stream === false) {
                    throw new RuntimeException("File {$relative} tidak dapat dibaca.");
                }

                try {
                    if (! $this->disk()->writeStream($key, $stream)) {
                        throw new RuntimeException("Objek {$key} tidak dapat ditulis.");
                    }
                } finally {
                    fclose($stream);
                }

                $published = true;
            }

            if (! $published) {
                throw new RuntimeException('Deployment tidak berisi file.');
            }

            File::deleteDirectory($workspace);
        } catch (\Throwable $exception) {
            try {
                $this->deletePrefix($prefix);
            } catch (\Throwable) {
                // Preserve the publish failure; maintenance can remove a
                // prefix if the provider also rejects the cleanup request.
            }

            throw $exception;
        }
    }

    /**
     * Materialize a stored prefix into a local workspace.
     *
     * @return bool true when at least one object was copied
     */
    public function materializePrefix(string $prefix, string $destination): bool
    {
        $copied = false;
        $prefix = trim($prefix, '/');

        foreach ($this->files($prefix) as $key) {
            $relative = $this->relativeToPrefix($key, $prefix);
            $target = $this->localTarget($destination, $relative);
            File::ensureDirectoryExists(dirname($target));
            $this->downloadToPath($key, $target);
            $copied = true;
        }

        return $copied;
    }

    public function materializeFile(string $key, string $destination): void
    {
        if (! $this->exists($key)) {
            throw new RuntimeException("Objek {$key} tidak ditemukan.");
        }

        File::ensureDirectoryExists(dirname($destination));
        $this->downloadToPath($key, $destination);
    }

    public function lastModified(string $key): ?int
    {
        try {
            if (! $this->exists($key)) {
                return null;
            }

            return (int) $this->disk()->lastModified($key);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Return the newest modification time under a prefix.
     */
    public function lastModifiedPrefix(string $prefix): ?int
    {
        $latest = null;

        foreach ($this->files($prefix) as $key) {
            $modified = $this->lastModified($key);
            if ($modified !== null && ($latest === null || $modified > $latest)) {
                $latest = $modified;
            }
        }

        return $latest;
    }

    private function normalizePrefix(string $prefix): string
    {
        $prefix = trim(str_replace('\\', '/', $prefix), '/');
        if ($prefix === '') {
            throw new InvalidArgumentException('Prefix objek tidak boleh kosong.');
        }

        foreach (explode('/', $prefix) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Prefix objek tidak aman.');
            }
        }

        return $prefix;
    }

    private function downloadToPath(string $key, string $destination): void
    {
        $input = $this->disk()->readStream($key);
        if (! is_resource($input)) {
            throw new RuntimeException("Objek {$key} tidak dapat dibaca.");
        }

        $output = fopen($destination, 'wb');
        if ($output === false) {
            fclose($input);
            throw new RuntimeException("Berkas {$destination} tidak dapat ditulis.");
        }

        try {
            if (stream_copy_to_stream($input, $output) === false) {
                throw new RuntimeException("Objek {$key} tidak dapat diunduh.");
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function relativeToPrefix(string $key, string $prefix): string
    {
        $key = trim(str_replace('\\', '/', $key), '/');
        $prefix = trim(str_replace('\\', '/', $prefix), '/');
        $start = $prefix === '' ? 0 : strlen($prefix) + 1;

        if ($prefix !== '' && ! str_starts_with($key, $prefix.'/')) {
            throw new RuntimeException("Objek {$key} berada di luar prefix {$prefix}.");
        }

        $relative = substr($key, $start);
        if ($relative === '') {
            throw new RuntimeException("Objek {$key} bukan file di bawah {$prefix}.");
        }

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException("Objek {$key} memiliki path tidak aman.");
            }
        }

        return $relative;
    }

    private function localTarget(string $root, string $relative): string
    {
        $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $rootReal = realpath($root);
        $parentReal = realpath(dirname($target));

        if ($rootReal !== false && $parentReal !== false
            && ! str_starts_with(strtolower($parentReal.DIRECTORY_SEPARATOR), strtolower($rootReal.DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Objek berada di luar workspace.');
        }

        return $target;
    }
}
