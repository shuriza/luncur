<?php

namespace App\Services;

use App\Support\DeploymentRules;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Reads a user-supplied archive or directory into a safe file set.
 *
 * This is the untrusted-input boundary: an archive from a customer decides what
 * paths, sizes, and file types enter the system. Every rule that rejects a
 * traversal, a symlink, a Windows device name, a case collision, or an oversize
 * extraction lives here, in one place, so the upload path, the asset path, and
 * the editor path cannot each enforce a slightly different subset.
 */
class DeploymentArchiveService
{
    /**
     * Extract a ZIP into a staging directory, refusing anything unsafe.
     *
     * The archive is validated in full before a single byte is written: an
     * archive that would be rejected must not leave a partial extraction behind.
     */
    public function extractZip(string $archivePath, string $destination): void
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

                if (count($entries) + 1 > DeploymentRules::MAX_FILES) {
                    throw ValidationException::withMessages(['upload' => 'Arsip maksimal berisi 2.000 file.']);
                }

                if ($size < 0 || $totalSize > DeploymentRules::MAX_EXTRACTED_BYTES) {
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
     * The folder a ZIP's site lives in, when the archive wraps its files.
     *
     * A ZIP built by "compress this folder" has every path under one directory,
     * which would otherwise put the site one level deeper than the URL expects.
     * The longest common prefix containing an `index.html` is that folder.
     *
     * @param  list<array{index: int, path: string, size: int}>  $entries
     */
    public function basePrefix(array $entries): string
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

    /**
     * Reject a path that is not a safe relative path inside a site.
     *
     * Covers traversal, absolute paths, ambiguous trailing characters, NTFS
     * alternate data streams, and reserved Windows device names — the names a
     * case-insensitive filesystem would silently reinterpret.
     */
    public function assertSafeRelativePath(string $path): void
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

    /**
     * Resolve a relative path under a root, refusing anything that escapes it.
     */
    public function safeAbsolutePath(string $root, string $relative): string
    {
        $this->assertSafeRelativePath(str_replace('\\', '/', $relative));

        return $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * Hash and describe every file in a prepared directory.
     *
     * @return list<array{path: string, mime_type: string, size: int, sha256: string, editable: bool}>
     */
    public function manifest(string $directory): array
    {
        $manifest = [];

        foreach (File::allFiles($directory) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $size = $file->getSize();
            if ($size === false) {
                throw ValidationException::withMessages(['upload' => "Ukuran file {$relative} tidak dapat dibaca."]);
            }
            $extension = strtolower($file->getExtension());

            /*
             * Read the bytes once when they are needed for the text check, and
             * hash those bytes; otherwise stream the hash so a large file is
             * never loaded into memory. Reading for the hash and again for
             * `isText()` read every editable file twice.
             */
            $needsContents = $size <= DeploymentRules::MAX_EDIT_BYTES
                && in_array($extension, DeploymentRules::EDITABLE_EXTENSIONS, true);

            $contents = $needsContents ? File::get($file->getPathname()) : null;
            $hash = $contents !== null
                ? hash('sha256', $contents)
                : hash_file('sha256', $file->getPathname());

            if ($hash === false) {
                throw ValidationException::withMessages(['upload' => "File {$relative} tidak dapat dibaca."]);
            }

            $manifest[] = [
                'path' => $relative,
                'mime_type' => DeploymentRules::mimeTypeFor($extension) ?? (File::mimeType($file->getPathname()) ?: 'application/octet-stream'),
                'size' => $size,
                'sha256' => $hash,
                'editable' => $contents !== null && DeploymentRules::isText($contents),
            ];
        }

        return $manifest;
    }

    /**
     * Create a fresh local staging directory with an unguessable name.
     */
    public function makeStagingDirectory(): string
    {
        return app(LocalWorkspace::class)->makeDirectory(StorageAreas::STAGING);
    }

    /**
     * Create a temporary local directory for an archive operation.
     */
    public function makeTemporaryDirectory(string $area): string
    {
        return app(LocalWorkspace::class)->makeDirectory($area);
    }
}
