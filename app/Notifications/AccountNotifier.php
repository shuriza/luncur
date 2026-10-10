<?php

namespace App\Notifications;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\StorageQuotaService;

/**
 * The one place that decides which owner notifications are sent.
 *
 * Keeping it here means a caller never reaches into `Notification::route()`
 * itself, and the "send once" rules live next to each other instead of being
 * re-derived at every event site.
 */
class AccountNotifier
{
    /** The percentage at which an account is told its storage is nearly full. */
    public const STORAGE_WARNING_PERCENT = 80.0;

    /**
     * Warn an account that it has crossed the storage threshold.
     *
     * The marker on the account makes this fire once per crossing: it is set
     * when the warning goes out and cleared as soon as usage falls back below
     * the threshold, so a later crossing warns again. Below the threshold this
     * is a no-op, which is why callers can invoke it unconditionally.
     */
    public function storageNearlyFull(User $user, float $percent): void
    {
        if ($percent < self::STORAGE_WARNING_PERCENT) {
            // Back below the line: clear the marker so a later crossing warns
            // again. Written through the query builder so it does not depend on
            // how stale this in-memory model is.
            if ($user->storage_warned_at !== null) {
                User::whereKey($user->id)->update(['storage_warned_at' => null]);
                $user->storage_warned_at = null;
            }

            return;
        }

        /*
         * Claim the warning atomically. Two revisions can commit at once, and
         * each would see an unset marker if the check and the write were
         * separate — both would then email the owner for one crossing. Only the
         * request whose conditional update actually changed a row sends.
         */
        $claimed = User::whereKey($user->id)
            ->whereNull('storage_warned_at')
            ->update(['storage_warned_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $user->notify(new StorageNearlyFullNotification($percent));
    }

    public function deploymentFailed(Deployment $deployment, string $reason): void
    {
        $project = $deployment->project;
        if (! $project instanceof Project) {
            return;
        }

        $owner = $project->user;
        if (! $owner instanceof User) {
            return;
        }

        $owner->notify(new DeploymentFailedNotification(
            $project->name,
            $reason,
            url('/projects/'.$project->id),
        ));
    }

    public function domainVerified(Project $project, string $host): void
    {
        $owner = $project->user;
        if (! $owner instanceof User) {
            return;
        }

        $owner->notify(new DomainVerifiedNotification($project->name, $host));
    }

    /**
     * Warn after a revision lands, using the account's own quota figures.
     *
     * Reads the summary rather than a passed-in number so every revision path
     * (upload, editor, asset, restore) warns from the same computation.
     */
    public function storageNearlyFullFor(User $user): void
    {
        $summary = app(StorageQuotaService::class)->summaryFor($user);
        $this->storageNearlyFull($user, $summary['percent']);
    }

    /**
     * Re-evaluate the marker after usage drops, without ever sending.
     *
     * Freeing space (purging a project, deleting revisions) is not followed by
     * a commit, so without this the marker set at the first crossing would stay
     * and suppress the warning at the next one. It only clears: dropping back
     * below the line is not itself a warning.
     */
    public function refreshStorageWarning(User $user): void
    {
        if ($user->storage_warned_at === null) {
            return;
        }

        $summary = app(StorageQuotaService::class)->summaryFor($user);

        if ($summary['percent'] < self::STORAGE_WARNING_PERCENT) {
            User::whereKey($user->id)->update(['storage_warned_at' => null]);
            $user->storage_warned_at = null;
        }
    }
}
