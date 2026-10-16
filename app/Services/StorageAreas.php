<?php

namespace App\Services;

/**
 * The named areas of the private store.
 *
 * Four directories hold every artefact: `sites` (published and working
 * revisions), `staging` (work in progress), `exports` and `backups` (archives
 * awaiting a download). Their names were previously written as string literals
 * in six services, which meant the writer, the sweeper, and the quota report
 * each had their own copy of the layout — and a rename would have silently
 * orphaned content, because the sweeper decides what is stale by looking in a
 * path it spells itself.
 *
 * Object storage has no directories, so these will eventually be key prefixes
 * rather than paths. Resolving them here keeps that a change in one place, with
 * the callers unchanged.
 */
final class StorageAreas
{
    public const SITES = 'sites';

    public const STAGING = 'staging';

    public const EXPORTS = 'exports';

    public const BACKUPS = 'backups';

    public const INCOMING = 'incoming';

    /**
     * The key an area's content lives under.
     *
     * On an object store this would answer with a prefix instead of a path, and
     * that is the shape the eventual port needs. It refuses to, for now: the
     * callers have not been ported, and handing a bare prefix to code that
     * still calls `File::isDirectory()` would resolve it against the working
     * directory — writing tenant content where nothing looks for it, with no
     * error anywhere. Refusing is the honest answer until the port lands.
     */
    public static function path(string $area): string
    {
        if (! ContentDisk::isLocal()) {
            throw new \RuntimeException(
                'Disk konten "'.ContentDisk::name().'" belum didukung: area penyimpanan '
                .'masih dijalankan dengan operasi direktori. Pakai disk lokal '
                .'(LUNCUR_CONTENT_DISK=local) sampai pemanggilnya diporting.',
            );
        }

        return storage_path('app/private/'.$area);
    }
}
