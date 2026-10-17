<?php

namespace App\Services;

/**
 * Stable area names shared by the content store and the local workspace.
 *
 * Immutable site snapshots and parked incoming uploads use these names as
 * object-key prefixes. ZIP extraction and temporary archive creation use the
 * local workspace areas, because those operations require seekable paths.
 */
final class StorageAreas
{
    public const SITES = 'sites';

    public const STAGING = 'staging';

    public const EXPORTS = 'exports';

    public const BACKUPS = 'backups';

    public const INCOMING = 'incoming';

    /**
     * Resolve a local workspace area.
     *
     * This method is intentionally limited to scratch areas. Durable content
     * must go through ContentStore so an object disk is never mistaken for an
     * operating-system path.
     */
    public static function workspacePath(string $area): string
    {
        if (! in_array($area, [self::STAGING, self::EXPORTS, self::BACKUPS], true)) {
            throw new \InvalidArgumentException("Area {$area} bukan workspace lokal.");
        }

        $path = storage_path('app/private/'.$area);

        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * Return a content-key prefix.
     */
    public static function prefix(string $area): string
    {
        return trim($area, '/');
    }

    /**
     * Local compatibility path for diagnostics and existing local tooling.
     *
     * Site paths are not used by the object-store code path. Refusing them on a
     * non-local disk keeps accidental legacy filesystem access loud.
     */
    public static function path(string $area): string
    {
        if (! ContentDisk::isLocal() && in_array($area, [self::SITES, self::INCOMING], true)) {
            throw new \RuntimeException(
                'Area content "'.ContentDisk::name().'" harus diakses melalui ContentStore, bukan path lokal.',
            );
        }

        return storage_path('app/private/'.$area);
    }
}
