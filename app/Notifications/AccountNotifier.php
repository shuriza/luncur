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
            if ($user->storage_warned_at !== null) {
                $user->forceFill(['storage_warned_at' => null])->save();
            }

            return;
        }

        if ($user->storage_warned_at !== null) {
            return;
        }

        $user->notify(new StorageNearlyFullNotification($percent));
        $user->forceFill(['storage_warned_at' => now()])->save();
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
}
