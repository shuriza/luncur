<?php

namespace App\Console\Commands;

use App\Services\DeploymentWebhookService;
use Illuminate\Console\Command;

class RequeueDeploymentWebhooksCommand extends Command
{
    protected $signature = 'luncur:requeue-webhooks {--age=60 : Minimum age in seconds for a pending delivery}';

    protected $description = 'Requeue pending deployment webhook deliveries';

    public function handle(DeploymentWebhookService $webhooks): int
    {
        $age = (int) $this->option('age');
        if ($age < 0) {
            $this->error('Opsi --age harus berupa angka nol atau lebih.');

            return self::FAILURE;
        }

        $count = $webhooks->requeuePending($age);
        $this->info("Mengantrekan ulang {$count} pengiriman webhook.");

        return self::SUCCESS;
    }
}
