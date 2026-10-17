<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * The one configured disk that holds durable tenant content.
 *
 * ZIP extraction and archive creation still use a local workspace, but the
 * immutable snapshots and queued-upload objects go through this disk. Resolving
 * it late matters because tests and maintenance commands may change the disk
 * configuration after the application container has booted.
 */
final class ContentDisk
{
    private static ?FilesystemAdapter $localDisk = null;

    private static ?string $localDiskRoot = null;

    private static ?FilesystemAdapter $localSourceDisk = null;

    /**
     * The resolved content disk.
     */
    public static function disk(): FilesystemAdapter
    {
        $name = self::name();
        $config = config('filesystems.disks.'.$name, []);

        if ($name === 'local' && is_array($config) && ($config['driver'] ?? null) === 'local') {
            $configuredDisk = Storage::disk($name);
            $configuredRoot = self::normalizeRoot($configuredDisk->path(''));
            $configRoot = self::normalizeRoot((string) ($config['root'] ?? ''));

            // Storage::fake() and Storage::set() replace the manager's disk
            // without changing its config. Preserve that explicit override.
            if ($configRoot !== '' && $configuredRoot !== $configRoot) {
                return $configuredDisk;
            }
            $root = storage_path('app/private');
            $defaultRoot = self::normalizeRoot(base_path('storage/app/private'));

            if ($configRoot !== ''
                && $configRoot !== self::normalizeRoot($root)
                && $configRoot !== $defaultRoot) {
                return $configuredDisk;
            }

            if (self::$localDisk === null
                || self::$localDiskRoot !== $root
                || self::$localSourceDisk !== $configuredDisk) {
                $config['root'] = $root;
                $disk = Storage::build($config);

                if (! $disk instanceof FilesystemAdapter) {
                    throw new \RuntimeException('The configured local content disk did not resolve to a filesystem adapter.');
                }

                self::$localDisk = $disk;
                self::$localDiskRoot = $root;
                self::$localSourceDisk = $configuredDisk;
            }

            return self::$localDisk;
        }

        return Storage::disk($name);
    }

    private static function normalizeRoot(string $path): string
    {
        return strtolower(rtrim(str_replace('\\', '/', $path), '/'));
    }

    /**
     * Whether the configured disk is backed by a local filesystem.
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
     * Whether the configured Flysystem disk supports the content-store API.
     *
     * The port uses ordinary Flysystem operations — streams, listing,
     * metadata, and prefix deletion — rather than local directory semantics.
     * That works for local and S3-compatible disks (and for other compatible
     * adapters) without making a bucket look like an operating-system path.
     */
    public static function supportsNonLocal(): bool
    {
        $driver = config('filesystems.disks.'.self::name().'.driver');

        return is_string($driver) && $driver !== '' && $driver !== 'local';
    }

    /**
     * Whether the configured disk is one this release can use.
     */
    public static function isUsable(): bool
    {
        return self::isLocal() || self::supportsNonLocal();
    }
}
