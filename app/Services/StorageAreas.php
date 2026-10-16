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
     * On a local disk this reads back as an absolute path, which is why the
     * callers that still walk it with directory primitives keep working. On
     * object storage it is a prefix. Either way the layout is spelled once.
     */
    public static function path(string $area): string
    {
        if (ContentDisk::isLocal()) {
            return storage_path('app/private/'.$area);
        }

        return $area;
    }
}
