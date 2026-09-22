<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Console\Command;

/**
 * Permanently removes projects that have been in the trash longer than the
 * configured retention window. Only projects the owner already deleted are
 * eligible; nothing active is touched.
 */
class PurgeTrashCommand extends Command
{
    protected $signature = 'luncur:purge-trash {--days= : Override the configured retention window}';

    protected $description = 'Delete projects that have been in the trash past the retention window';

    public function handle(ProjectService $projects, SiteDeploymentService $deployments): int
    {
        $days = (int) ($this->option('days') ?? config('luncur.trash_days', 7));
        $cutoff = now()->subDays(max(0, $days));

        $expired = Project::onlyTrashed()
            ->where('deleted_at', '<=', $cutoff)
            ->get();

        foreach ($expired as $project) {
            // Removing the rows first would orphan the directories, so the
            // filesystem goes first — the same order every purge caller uses.
            $deployments->deleteProjectFiles($project);
            $projects->purge($project);
        }

        $this->info($expired->isEmpty()
            ? 'Tidak ada proyek di sampah yang melewati batas retensi.'
            : "Menghapus permanen {$expired->count()} proyek dari sampah.");

        return self::SUCCESS;
    }
}
