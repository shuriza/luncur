<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDeploymentJob;
use Illuminate\Console\Command;

class ReapDeploymentsCommand extends Command
{
    protected $signature = 'luncur:reap-deployments';

    protected $description = 'Fail revisions whose preparation stopped making progress';

    public function handle(): int
    {
        $reaped = ProcessDeploymentJob::reapStale();

        $this->info($reaped === 0
            ? 'Tidak ada revisi terbengkalai.'
            : "Menandai {$reaped} revisi sebagai gagal.");

        return self::SUCCESS;
    }
}
