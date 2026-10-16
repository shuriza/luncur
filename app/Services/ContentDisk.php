<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The one disk that holds tenant content.
 *
 * Revisions, staging areas, exports, backups, and parked uploads all live under
 * a single disk, so the layout has one definition and moving to object storage
 * is a configuration change rather than a rewrite. Today every service still
 * spells `storage_path('app/private/…')` and then walks it with directory
 * primitives; those call sites are the ones this class exists to retire, and the
 * guard in `ContentStoreUsageTest` is what stops new ones appearing.
 *
 * The disk is resolved late rather than at boot: tests reconfigure disks
 * between assertions, and a disk captured in a constructor would keep pointing
 * at whichever root existed when the container built it.
 */
final class ContentDisk
{
    /**
     * The disk named by configuration.
     */
    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('luncur.content_disk', 'local'));
    }

    /**
     * Whether the configured disk is backed by a local filesystem.
     *
     * A few operations genuinely need one: ZIP archives can only be built from
     * seekable paths, so exports still spool through a temporary directory.
     * Callers ask this instead of assuming, because the answer changes with
     * configuration and not with the code that runs.
     */
    public static function isLocal(): bool
    {
        return config('filesystems.disks.'.self::name().'.driver') === 'local';
    }

    /**
     * The name of the configured disk, for messages and probes.
     */
    public static function name(): string
    {
        return (string) config('luncur.content_disk', 'local');
    }
}
