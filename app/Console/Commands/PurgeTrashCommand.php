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
        $days = $this->retentionDays();

        // A bad override is refused outright: falling back to zero would turn a
        // typo into "everything in the trash is expired", which is permanent.
        if ($days === null) {
            $this->error('Opsi --days harus berupa angka bulat minimal 1.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);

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

    /**
     * The retention window in days, or null when the override is unusable.
     *
     * An empty or non-numeric `--days=` is an error, not zero: `(int)` would
     * silently accept both and delete the entire trash.
     */
    private function retentionDays(): ?int
    {
        $override = $this->option('days');

        // No option at all: the configured window applies.
        if ($override === null) {
            $configured = (int) config('luncur.trash_days', 7);

            return $configured >= 1 ? $configured : null;
        }

        if (preg_match('/^\d+$/', trim($override)) === 1) {
            $days = (int) trim($override);

            return $days >= 1 ? $days : null;
        }

        return null;
    }
}
