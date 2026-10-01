<?php

namespace App\Services;

use App\Jobs\ProcessDeploymentJob;
use App\Models\Deployment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Readiness of the infrastructure this application depends on.
 *
 * The report is deliberately honest: a component is only `ok` when it was
 * actually observed working. Nothing here contacts an external service, and a
 * failure to check is reported as such rather than as success.
 *
 * Two severities are distinguished because they answer different questions:
 *
 *  - `critical` components (database, storage) decide whether the instance may
 *    take traffic at all. If one is down the process cannot serve a request.
 *  - `advisory` components (queue, mail) affect background behaviour — a stuck
 *    queue or a log mailer — but the web tier keeps serving, so they must not
 *    pull the instance out of a load balancer.
 */
class HealthCheckService
{
    /**
     * @return array{
     *     status: 'ok'|'degraded'|'down',
     *     checks: array<string, array{status: 'ok'|'degraded'|'down', severity: 'critical'|'advisory', detail: string}>
     * }
     */
    public function report(): array
    {
        $checks = [
            'database' => $this->database(),
            'storage' => $this->storage(),
            'queue' => $this->queue(),
            'mail' => $this->mail(),
        ];

        return [
            'status' => $this->overall($checks),
            'checks' => $checks,
        ];
    }

    /**
     * Whether the instance may serve traffic: every critical component is up.
     *
     * @param  array<string, array{status: string, severity: string, detail: string}>  $checks
     */
    public function ready(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check['severity'] === 'critical' && $check['status'] !== 'ok') {
                return false;
            }
        }

        return true;
    }

    /** @return array{status: 'ok'|'degraded'|'down', severity: 'critical', detail: string} */
    private function database(): array
    {
        $connection = (string) config('database.default');

        try {
            DB::connection()->getPdo();

            $pending = count(app('migrator')->getMigrationFiles(database_path('migrations')));
            $ran = (int) DB::table('migrations')->count();

            if ($ran < $pending) {
                return $this->check('degraded', 'critical', "{$connection}: {$ran}/{$pending} migrasi dijalankan");
            }

            return $this->check('ok', 'critical', $connection);
        } catch (Throwable $exception) {
            return $this->check('down', 'critical', $exception->getMessage());
        }
    }

    /** @return array{status: 'ok'|'degraded'|'down', severity: 'critical', detail: string} */
    private function storage(): array
    {
        try {
            $root = Storage::disk('local')->path('');

            if (! is_dir($root)) {
                return $this->check('down', 'critical', 'direktori penyimpanan tidak ada');
            }

            if (! is_writable($root)) {
                return $this->check('down', 'critical', 'direktori penyimpanan tidak dapat ditulis');
            }

            $free = @disk_free_space($root);
            if (is_float($free)) {
                $megabytes = (int) round($free / 1048576);
                $limit = (int) config('luncur.account_storage_bytes', 10737418240);

                // Below twice the per-account ceiling there is no longer room
                // for one full account, which is the point at which an operator
                // has to act.
                if ($free < $limit * 2) {
                    return $this->check('degraded', 'critical', "ruang bebas {$megabytes} MB");
                }

                return $this->check('ok', 'critical', "ruang bebas {$megabytes} MB");
            }

            return $this->check('ok', 'critical', 'dapat ditulis');
        } catch (Throwable $exception) {
            return $this->check('down', 'critical', $exception->getMessage());
        }
    }

    /** @return array{status: 'ok'|'degraded'|'down', severity: 'advisory', detail: string} */
    private function queue(): array
    {
        if (! (bool) config('luncur.queue_deployments')) {
            return $this->check('ok', 'advisory', 'nonaktif — unggahan diproses di request');
        }

        $driver = (string) config('queue.default');
        if ($driver === 'sync') {
            return $this->check('degraded', 'advisory', 'antrean aktif tetapi driver masih sync');
        }

        $connection = config('queue.connections.'.$driver);
        $retryAfter = is_array($connection) && is_numeric($connection['retry_after'] ?? null)
            ? (int) $connection['retry_after']
            : null;

        if ($retryAfter !== null && $retryAfter <= ProcessDeploymentJob::TIMEOUT_SECONDS) {
            return $this->check('degraded', 'advisory', "retry_after {$retryAfter}s ≤ timeout job");
        }

        try {
            $waiting = (int) DB::table('jobs')->count();
            $processing = Deployment::query()->where('status', Deployment::STATUS_PROCESSING)->count();

            if ($waiting + $processing > 0) {
                return $this->check('degraded', 'advisory', "{$waiting} menunggu, {$processing} diproses");
            }
        } catch (Throwable) {
            return $this->check('degraded', 'advisory', 'tabel jobs tidak dapat dibaca');
        }

        return $this->check('ok', 'advisory', $driver);
    }

    /** @return array{status: 'ok'|'degraded'|'down', severity: 'advisory', detail: string} */
    private function mail(): array
    {
        $mailer = (string) config('mail.default');

        if ($mailer === 'log' || $mailer === 'array') {
            return $this->check('degraded', 'advisory', "MAIL_MAILER={$mailer}");
        }

        return $this->check('ok', 'advisory', $mailer);
    }

    /**
     * @param  array<string, array{status: string, severity: string, detail: string}>  $checks
     * @return 'ok'|'degraded'|'down'
     */
    private function overall(array $checks): string
    {
        $statuses = array_column($checks, 'status');

        if (in_array('down', $statuses, true)) {
            return 'down';
        }

        if (in_array('degraded', $statuses, true)) {
            return 'degraded';
        }

        return 'ok';
    }

    /**
     * @param  'ok'|'degraded'|'down'  $status
     * @param  'critical'|'advisory'  $severity
     * @return array{status: 'ok'|'degraded'|'down', severity: 'critical'|'advisory', detail: string}
     */
    private function check(string $status, string $severity, string $detail): array
    {
        return ['status' => $status, 'severity' => $severity, 'detail' => $detail];
    }
}
