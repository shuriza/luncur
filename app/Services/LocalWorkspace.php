<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Local, seekable scratch space used while assembling content.
 *
 * This is deliberately separate from ContentStore. ZIP extraction and
 * ZipArchive both require operating-system paths, while durable snapshots must
 * remain usable when the configured content disk is S3-compatible.
 */
final class LocalWorkspace
{
    public function path(string $area): string
    {
        return StorageAreas::workspacePath($area);
    }

    public function makeDirectory(string $area): string
    {
        $directory = $this->path($area).DIRECTORY_SEPARATOR.Str::ulid();
        File::ensureDirectoryExists($directory);

        return $directory;
    }

    public function makeTemporaryFile(string $area, string $prefix): string
    {
        $directory = $this->path($area);
        File::ensureDirectoryExists($directory);

        $file = tempnam($directory, $prefix);
        if ($file === false) {
            throw new \RuntimeException('Berkas sementara tidak dapat disiapkan.');
        }

        return $file;
    }
}
