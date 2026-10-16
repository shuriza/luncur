<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * No new code may walk the content store with filesystem primitives.
 *
 * The store is moving to object storage, where directories do not exist.
 * `File::isDirectory()`, `File::allFiles()`, `File::moveDirectory()`, and
 * `filemtime()` do not fail there — they return false, empty, and false, which
 * is worse: maintenance would report every revision as missing, orphan sweeps
 * would find nothing, and the stale-file pruner would silently stop reclaiming.
 * Nothing would throw, and the operator panel would cry data loss on day one.
 *
 * The existing call sites are enumerated here rather than fixed in one commit:
 * porting them is the rest of Batch 20, and a guard that failed today would
 * only be deleted. What this enforces is that the number does not grow, and
 * that each remaining line is one someone has to justify removing.
 *
 * Two kinds of use are allowed. Temporary files in the operating system's own
 * temp directory stay local on any driver — ZIP archives can only be built from
 * seekable paths — so reading an upload's `getRealPath()` is fine. So is this
 * test's own scanning of `app/`.
 */
class ContentStoreUsageTest extends TestCase
{
    /**
     * Every remaining primitive call site, as `file => measured count`.
     *
     * A count that goes up fails the guard. A count that goes down does not, so
     * porting work can delete entries as it lands.
     */
    private const ALLOWED = [
        'app/Jobs/ProcessDeploymentJob.php' => 1,
        'app/Services/DeploymentArchiveService.php' => 3,
        'app/Services/DeploymentAssetService.php' => 4,
        'app/Services/DeploymentCommitter.php' => 5,
        'app/Services/DeploymentFilePlanner.php' => 4,
        'app/Services/DeploymentSnapshotService.php' => 5,
        'app/Services/LocalStorageCapacity.php' => 3,
        'app/Services/ProjectBackupService.php' => 4,
        'app/Services/SiteDeploymentService.php' => 8,
        'app/Services/StorageMaintenanceService.php' => 10,
    ];

    /**
     * Calls that mean "this code assumes a real filesystem".
     */
    private const PRIMITIVES = [
        'File::isDirectory',
        'File::allFiles',
        'File::files',
        'File::directories',
        'File::moveDirectory',
        'File::copyDirectory',
        'File::deleteDirectory',
        'File::ensureDirectoryExists',
        'File::isEmptyDirectory',
        'File::makeDirectory',
        'filemtime',
        'disk_free_space',
        'disk_total_space',
        'is_dir',
        'is_writable',
        'scandir',
        'glob',
        'rmdir',
        'mkdir',
    ];

    public function test_no_unlisted_file_walks_the_content_store(): void
    {
        $offenders = [];

        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            $count = $this->primitives((string) File::get($file->getRealPath()));

            if ($count === 0) {
                continue;
            }

            if (! array_key_exists($relative, self::ALLOWED)) {
                $offenders[] = "{$relative} ({$count})";
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Berkas baru memakai primitif filesystem pada penyimpanan konten. '
            .'Pakai ContentDisk/Storage atau daftarkan berkas ini di ALLOWED: '.implode(', ', $offenders),
        );
    }

    public function test_no_listed_file_grows_its_use_of_primitives(): void
    {
        $grown = [];

        foreach (self::ALLOWED as $relative => $budget) {
            $absolute = app_path(str_replace('app/', '', $relative));

            if (! is_file($absolute)) {
                $grown[] = "{$relative} (berkas tidak ada lagi — hapus dari ALLOWED)";

                continue;
            }

            $count = $this->primitives((string) File::get($absolute));

            if ($count > $budget) {
                $grown[] = "{$relative}: {$count} > {$budget}";
            }
        }

        $this->assertSame(
            [],
            $grown,
            'Pemakaian primitif filesystem bertambah. Porting akan memindahkan '
            .'pemanggil ke ContentDisk — jangan tambah yang baru: '.implode(', ', $grown),
        );
    }

    /**
     * How many primitives a file uses, ignoring comments.
     *
     * Comments and docblocks name these functions constantly — including in
     * this very file's explanation of why they are dangerous — so counting raw
     * text would flag prose as code.
     */
    private function primitives(string $source): int
    {
        $stripped = preg_replace(
            ['#/\*.*?\*/#s', '#//[^\n]*#', '#^\s*\*[^\n]*#m'],
            '',
            $source,
        );

        $count = 0;

        foreach (self::PRIMITIVES as $primitive) {
            $count += preg_match_all(
                '/(?<![\w:\\\\$])'.preg_quote($primitive, '/').'\s*\(/',
                (string) $stripped,
            );
        }

        return $count;
    }
}
