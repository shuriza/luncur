<?php

namespace App\Contracts;

/**
 * How much room the content store has left.
 *
 * Local disks answer this with `disk_free_space()`. Object storage cannot: there
 * is no filesystem to ask, and a bucket is usually treated as unbounded. The
 * two callers that need this number — the operator panel and the guard that runs
 * before extracting a backup — should not care which kind of store is behind it,
 * so the question is asked here and answered by whichever implementation is in
 * use.
 *
 * A `null` answer means "unknown", not "full". Every caller treats that as
 * permission to proceed, because refusing an upload on a guess is worse than
 * accepting one and failing loudly later.
 */
interface StorageCapacity
{
    /**
     * Free bytes in the content store, or null when the store cannot say.
     */
    public function freeBytes(): ?int;

    /**
     * Whether the store accepts writes right now.
     *
     * A local disk answers this by inspecting the directory. Object storage
     * cannot: a bucket has no directory to stat, and "can I write" is really
     * answered by whether credentials and permissions allow it. The health
     * probe should ask the question, not spell out how it is answered.
     */
    public function isWritable(): bool;

    /**
     * Free bytes below which the store counts as running low.
     *
     * The floor lives with the answers rather than with each caller, so the
     * doctor and the health probe cannot disagree about the same disk: both
     * compare against whatever this returns.
     */
    public function lowWaterMarkBytes(): int;
}
