<?php

use App\Console\Commands\PurgeTrashCommand;
use App\Console\Commands\ReapDeploymentsCommand;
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
