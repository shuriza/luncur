<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ScheduledPublication;
use App\Models\User;
use App\Support\ActivityActions;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Publication that happens later, decided now.
 *
 * The whole point of the feature is that nobody is watching when it fires, so
 * the guarantees have to be stronger than the dashboard's, not weaker:
 *
 *  - The revision is frozen at schedule time. Publishing "whatever is current
 *    by then" would make the button a lottery, because the working copy can
 *    change in the meantime.
 *  - The serving configuration is captured for the same reason.
 *  - Publication goes through `ProjectReleaseService::publish()`, the one
 *    funnel every other publish path uses. That is what makes the review gate
 *    from Batch 25 apply here without a second copy of the rule.
 */
class ScheduledPublicationService
{
    public function __construct(
        private ProjectReleaseService $releases,
    ) {}

    /**
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}  $configuration
     */
    public function schedule(
        Project $project,
        User $actor,
        Deployment $deployment,
        CarbonInterface $publishAt,
        array $configuration,
        ?string $note = null,
    ): ScheduledPublication {
        abort_unless($deployment->project_id === $project->id, 404);

        if (! $deployment->isReady()) {
            throw ValidationException::withMessages([
                'deployment_id' => $deployment->isFailed()
                    ? 'Revisi ini gagal disiapkan, jadi tidak bisa dijadwalkan.'
                    : 'Revisi ini masih disiapkan. Tunggu sampai selesai.',
            ]);
        }

        // Minutes are the granularity the form offers, so a second component
        // would only make two schedules that look identical fire differently.
        $publishAt = $publishAt->copy()->second(0);

        if ($publishAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'publish_at' => 'Waktu publikasi harus di masa depan.',
            ]);
        }

        if ($publishAt->greaterThan(now()->addDays(ScheduledPublication::MAX_HORIZON_DAYS))) {
            throw ValidationException::withMessages([
                'publish_at' => 'Publikasi terjadwal paling lama '.ScheduledPublication::MAX_HORIZON_DAYS.' hari ke depan.',
            ]);
        }

        $publication = ScheduledPublication::query()->create([
            'project_id' => $project->id,
            'deployment_id' => $deployment->id,
            'requested_by' => $actor->id,
            'publish_at' => $publishAt,
            'status' => ScheduledPublication::STATUS_PENDING,
            'configuration' => $configuration,
            'note' => $note,
        ]);

        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => ActivityActions::SCHEDULE_CREATED,
            'details' => [
                'schedule_id' => $publication->id,
                'deployment_id' => $deployment->id,
                'publish_at' => $publishAt->toIso8601String(),
            ],
        ]);

        return $publication;
    }

    public function cancel(Project $project, User $actor, ScheduledPublication $publication): void
    {
        abort_unless($publication->project_id === $project->id, 404);

        if (! $publication->isPending()) {
            throw ValidationException::withMessages([
                'schedule' => 'Publikasi terjadwal ini sudah selesai atau dibatalkan.',
            ]);
        }

        $publication->forceFill(['status' => ScheduledPublication::STATUS_CANCELLED])->save();

        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => ActivityActions::SCHEDULE_CANCELLED,
            'details' => [
                'schedule_id' => $publication->id,
                'deployment_id' => $publication->deployment_id,
            ],
        ]);
    }

    /**
     * Publish everything that is due, one row at a time.
     *
     * Each schedule is claimed inside its own transaction, so a failure on one
     * project neither rolls back nor indefinitely postpones another's.
     *
     * @return array{published: int, skipped: int, failed: int}
     */
    public function runDue(CarbonInterface $now): array
    {
        $outcome = ['published' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($this->duePublications($now) as $publication) {
            $outcome[$this->runOne($publication)]++;
        }

        return $outcome;
    }

    /**
     * Schedules that ran but could not publish, newest first.
     *
     * A skipped schedule is not something to retry — it is waiting on a
     * decision only a person can make. Reporting the reason is the difference
     * between "silent, and nobody knows the launch did not happen" and
     * something an operator can act on.
     *
     * @param  'skipped'|'failed'  $kind
     * @return list<ScheduledPublication>
     */
    public function blocked(string $kind): array
    {
        $status = $kind === 'failed'
            ? ScheduledPublication::STATUS_FAILED
            : ScheduledPublication::STATUS_PENDING;

        return array_values(ScheduledPublication::query()
            ->where('status', $status)
            ->whereNotNull('last_error')
            ->latest('updated_at')
            ->limit(20)
            ->get()
            ->all());
    }

    /** @return list<ScheduledPublication> */
    private function duePublications(CarbonInterface $now): array
    {
        return array_values(ScheduledPublication::query()
            ->where('status', ScheduledPublication::STATUS_PENDING)
            ->where('publish_at', '<=', $now)
            // Oldest first: two schedules for one project must fire in the order
            // they were asked for, or the older content would win.
            ->orderBy('publish_at')
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->all());
    }

    /** @return 'published'|'skipped'|'failed' */
    private function runOne(ScheduledPublication $publication): string
    {
        try {
            return DB::transaction(function () use ($publication): string {
                // Re-read under a lock: two scheduler nodes, or a manual publish
                // racing this one, must not both act on the same row.
                $current = ScheduledPublication::query()
                    ->whereKey($publication->id)
                    ->lockForUpdate()
                    ->first();

                if (! $current instanceof ScheduledPublication || ! $current->isPending()) {
                    return 'skipped';
                }

                $project = $current->project;
                $deployment = $current->deployment;

                // A trashed project or a deleted revision is gone for good, so
                // the row terminates rather than waiting forever.
                if (! $project instanceof Project || ! $deployment instanceof Deployment) {
                    return $this->fail($current, 'Proyek atau revisi tidak lagi tersedia.');
                }

                $blocker = $this->blocker($project, $deployment);

                // Every blocker here is reversible — a suspension can be lifted
                // and a revision can finish — so the row waits and reports why.
                if ($blocker !== null) {
                    return $this->skip($current, $blocker);
                }

                try {
                    $release = $this->releases->publish(
                        project: $project,
                        actor: $current->requester ?? $project->user,
                        deployment: $deployment,
                        // Captured at schedule time, so a routing change made
                        // while this waited cannot alter what goes live.
                        configuration: $current->configuration,
                        // No expected version: the schedule does not claim to be
                        // acting on a version anyone saw.
                        expectedVersion: null,
                        note: $current->note,
                    );
                } catch (ValidationException $exception) {
                    // Mostly the review gate refusing with `approval`, which a
                    // reviewer may still grant. Publishing late beats never.
                    return $this->skip($current, $this->firstMessage($exception));
                }

                $current->forceFill([
                    'status' => ScheduledPublication::STATUS_PUBLISHED,
                    'published_release_id' => $release->id,
                    'last_error' => null,
                ])->save();

                return 'published';
            });
        } catch (\Throwable $exception) {
            report($exception);

            return 'failed';
        }
    }

    /**
     * Why this schedule cannot publish yet, or null when it can.
     *
     * `ProjectReleaseService::publish()` does not check suspension: callers
     * reach it through `Gate::authorize('publish')`, which a scheduler has no
     * user for. Without this an operator's takedown would be undone by a timer
     * the owner set before it happened.
     */
    private function blocker(Project $project, Deployment $deployment): ?string
    {
        if ($project->isSuspended()) {
            return 'Proyek ini ditangguhkan, jadi publikasi ditunda sampai penangguhan dibuka.';
        }

        if (! $deployment->isReady()) {
            return $deployment->isFailed()
                ? 'Revisi yang dijadwalkan gagal disiapkan.'
                : 'Revisi yang dijadwalkan masih disiapkan.';
        }

        return null;
    }

    /** @return 'skipped' */
    private function skip(ScheduledPublication $publication, string $reason): string
    {
        $publication->forceFill(['last_error' => $reason])->save();

        return 'skipped';
    }

    /** @return 'failed' */
    private function fail(ScheduledPublication $publication, string $reason): string
    {
        $publication->forceFill([
            'status' => ScheduledPublication::STATUS_FAILED,
            'last_error' => $reason,
        ])->save();

        return 'failed';
    }

    private function firstMessage(ValidationException $exception): string
    {
        $messages = $exception->errors();
        $first = reset($messages);

        if (! is_array($first)) {
            return 'Publikasi terjadwal ditolak.';
        }

        $message = reset($first);

        return is_string($message) ? $message : 'Publikasi terjadwal ditolak.';
    }
}
