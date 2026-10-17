<?php

namespace App\Services;

use App\Contracts\StorageCapacity;
use Throwable;

/**
 * Room left in an object store, as far as one can be known.
 *
 * A bucket has no filesystem to ask, and is usually treated as unbounded, so
 * `freeBytes()` returns null: unknown, not full. That answer is safe only
 * because every caller treats null as permission to proceed — refusing an
 * upload on a guess is worse than accepting one and failing loudly later.
 *
 * `isWritable()` is the question that does have an answer, and it is answered
 * by trying: credentials, bucket policy, and endpoint reachability decide
 * whether a write succeeds, and none of them can be read off a directory that
 * does not exist. A tiny key is written and removed, because that is the only
 * honest way to know. The probe is deliberately cheap and it must not throw:
 * a health check that raises would be read as an outage by whatever polls it.
 */
class ObjectStorageCapacity implements StorageCapacity
{
    public function freeBytes(): ?int
    {
        return null;
    }

    public function isWritable(): bool
    {
        $disk = ContentDisk::disk();
        $probe = '.luncur-write-probe-'.bin2hex(random_bytes(8));
        $written = false;

        try {
            if (! $disk->put($probe, '')) {
                return false;
            }

            $written = true;

            return $disk->exists($probe);
        } catch (Throwable) {
            // An unreachable endpoint or a rejected credential is exactly the
            // condition this probe reports. Reporting it as an exception would
            // turn an operator warning into a fatal error in /readyz.
            return false;
        } finally {
            if ($written) {
                try {
                    $disk->delete($probe);
                } catch (Throwable) {
                    // Cleanup failure should not turn a successful write/read
                    // probe into a readiness outage.
                }
            }
        }
    }

    public function lowWaterMarkBytes(): int
    {
        return (int) config('luncur.storage_free_floor_bytes', 1073741824);
    }
}
