<?php

namespace App\Console\Commands;

use App\Services\ScheduledPublicationService;
use Illuminate\Console\Command;

/**
 * Publishes the schedules whose time has come.
 *
 * The command deliberately reports a skipped schedule as a success. A schedule
 * waiting on a suspended site or an ungranted review is doing its job; failing
 * the task would only fill the cron log and, worse, would make an operator
 * assume the feature is broken.
 */
class PublishScheduledCommand extends Command
{
    protected $signature = 'luncur:publish-scheduled';

    protected $description = 'Publish scheduled releases whose time has come';

    public function handle(ScheduledPublicationService $schedules): int
    {
        $outcome = $schedules->runDue(now());

        $this->info("Dipublikasikan {$outcome['published']}, ditunda {$outcome['skipped']}, gagal {$outcome['failed']}.");

        foreach (['skipped' => 'ditunda', 'failed' => 'gagal'] as $key => $label) {
            foreach ($schedules->blocked($key) as $publication) {
                $this->warn("{$label}: {$publication->id} — {$publication->last_error}");
            }
        }

        return self::SUCCESS;
    }
}
