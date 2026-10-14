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
    public function freeBytes(): ?int
    {
        $root = Storage::disk('local')->path('');

        $free = @disk_free_space($root);

        return is_float($free) ? (int) $free : null;
    }

    public function isWritable(): bool
    {
        $root = Storage::disk('local')->path('');

        return is_dir($root) && is_writable($root);
    }

    public function lowWaterMarkBytes(): int
    {
        return (int) config('luncur.storage_free_floor_bytes', 1073741824);
    }
}
