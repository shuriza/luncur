<?php

namespace App\Console\Commands;

use App\Models\ProjectTrafficDay;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Removes aggregated traffic rows older than the retention window.
 *
 * Analytics only ever reads 7, 30, or 90 days, so a row older than that is
 * unreachable — but it still occupies space and still has to be scanned by
 * nothing. This is a maintenance sweep, not a data-loss risk: nothing reads
 * these rows, and the window is measured in hundreds of days.
 */
class PruneTrafficCommand extends Command
{
    protected $signature = 'luncur:prune-traffic {--days= : Override the configured retention window}';

    protected $description = 'Delete aggregated traffic rows older than the retention window';

    public function handle(): int
    {
        $days = $this->retentionDays();

        // A bad override is refused rather than treated as zero: falling back
        // to zero would delete every traffic row in one run.
        if ($days === null) {
            $this->error('Opsi --days harus berupa angka bulat minimal 1.');

            return self::FAILURE;
        }

        $cutoff = Carbon::now('UTC')->startOfDay()->subDays($days)->toDateString();

        $deleted = ProjectTrafficDay::query()
            ->where('day', '<', $cutoff)
            ->delete();

        $this->info($deleted === 0
            ? 'Tidak ada baris traffic yang melewati batas retensi.'
            : "Menghapus {$deleted} baris traffic lebih lama dari {$days} hari.");

        return self::SUCCESS;
    }

    /**
     * The retention window in days, or null when the override is unusable.
     */
    private function retentionDays(): ?int
    {
        $override = $this->option('days');

        if ($override === null) {
            $configured = (int) config('luncur.traffic_retention_days', 400);

            return $configured >= 1 ? $configured : null;
        }

        if (preg_match('/^\d+$/', trim((string) $override)) === 1) {
            $days = (int) trim((string) $override);

            return $days >= 1 ? $days : null;
        }

        return null;
    }
}
