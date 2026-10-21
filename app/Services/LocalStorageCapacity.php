<?php

namespace App\Services;

use App\Contracts\StorageCapacity;
use Illuminate\Support\Facades\Storage;

/**
 * Free space on the local content disk.
 *
 * Today this is the only implementation. When object storage arrives, `hasRoom`
 * either reports an unbounded store or consults a configured ceiling; the
 * callers do not change, because none of them ever touched the filesystem
 * directly.
 */
class LocalStorageCapacity implements StorageCapacity
{
    /**
     * Free space is a diagnostic, never a gate.
     *
     * Resolving the disk rebuilds its adapter, and a root that cannot be used
     * makes Flysystem throw while creating it. That is exactly the moment an
     * operator opens the panel, so a broken store must answer "unknown" here
     * instead of taking the whole page down with it: the readiness check is
     * what reports the store as unusable.
     */
    public function freeBytes(): ?int
    {
        try {
            $root = Storage::disk('local')->path('');
        } catch (\Throwable) {
            return null;
        }

        $free = @disk_free_space($root);

        return is_float($free) ? (int) $free : null;
    }

    public function isWritable(): bool
    {
        try {
            $root = Storage::disk('local')->path('');
        } catch (\Throwable) {
            return false;
        }

        return is_dir($root) && is_writable($root);
    }

    public function lowWaterMarkBytes(): int
    {
        return (int) config('luncur.storage_free_floor_bytes', 1073741824);
    }
}
