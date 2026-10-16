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

    /**
     * Whether content may be held anywhere but the local disk.
     *
     * This is false today, and the reason is the whole of the remaining Batch 20
     * work: the writer and the sweeper still walk the store with directory
     * primitives — `isDirectory`, `moveDirectory`, `allFiles`, `filemtime` —
     * which on an object store do not fail, they return false, empty, and
     * false. `StorageAreas::path()` already knows how to answer with a key
     * prefix instead of a path, so pointing this at a bucket would not raise
     * anything: those bare prefixes would be handed to filesystem calls and
     * resolved against the working directory, writing tenant content somewhere
     * nobody is looking.
     *
     * So the swap is refused loudly instead. An installation that sets an
     * object disk today is told it is not supported yet — rather than being
     * allowed to half-work, which is how data is lost quietly.
     */
    public static function supportsNonLocal(): bool
    {
        return false;
    }

    /**
     * Whether the configured disk is one this release can actually use.
     *
     * Callers that would otherwise proceed on a false assumption — the doctor,
     * the readiness probe — ask this rather than trusting configuration.
     */
    public static function isUsable(): bool
    {
        return self::isLocal() || self::supportsNonLocal();
    }
}
