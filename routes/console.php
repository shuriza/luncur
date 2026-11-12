<?php

use App\Console\Commands\PruneTrafficCommand;
use App\Console\Commands\PublishScheduledCommand;
use App\Console\Commands\PurgeTrashCommand;
use App\Console\Commands\ReapDeploymentsCommand;
use App\Console\Commands\RequeueDeploymentWebhooksCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Background upkeep. Both entries are idempotent, so a missed run only delays
| cleanup instead of corrupting state. They require a running scheduler
| (`php artisan schedule:work` or a cron entry) to actually fire.
*/

// A worker that died mid-upload leaves a revision in `processing` and holds its
// reserved space; the reaper fails it and gives the space back.
Schedule::command(ReapDeploymentsCommand::class)
    ->everyTenMinutes()
    ->withoutOverlapping();

// Trashed projects keep their files until this runs. Retention is a product
// decision, so the window comes from configuration.
Schedule::command(PurgeTrashCommand::class)
    ->dailyAt('03:30')
    ->withoutOverlapping();

// A publication the owner asked for earlier. It runs on the minute because
// that is the granularity the schedule form offers, and it must not overlap:
// two passes claiming the same row would publish one revision twice.
Schedule::command(PublishScheduledCommand::class)
    ->everyMinute()
    ->withoutOverlapping(10);

// Aggregated traffic older than the analytics window is unreachable, so this
// only reclaims space. It runs off the hour to avoid colliding with the trash
// sweep on a single-threaded scheduler.
Schedule::command(PruneTrafficCommand::class)
    ->dailyAt('04:10')
    ->withoutOverlapping();

// A process can commit a delivery row and die before the queue dispatch. The
// outbox remains durable, so this pass safely hands it back to a worker.
Schedule::command(RequeueDeploymentWebhooksCommand::class)
    ->everyFiveMinutes()
    ->withoutOverlapping();
