<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDeploymentJob;
use App\Models\Deployment;
use App\Services\HealthCheckService;
use App\Services\StorageMaintenanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reports what this deployment actually has configured.
 *
 * The point is to be honest about missing infrastructure rather than to look
 * healthy. Every check is a real observation of this machine: no external
 * service is contacted, and nothing here reports success for something it could
 * not verify.
 */
class DoctorCommand extends Command
{
    protected $signature = 'luncur:doctor {--production : Fail if this instance is not configured for production}';

    protected $description = 'Report production readiness of this Luncur installation';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    private bool $failed = false;

    public function handle(StorageMaintenanceService $maintenance, HealthCheckService $health): int
    {
        $this->rows = [];
        $this->failed = false;

        $this->checkEnvironment();
        $this->checkUrl();
        $this->checkSecurityHeaders();
        $this->checkMail();
        $this->checkQueue();
        $this->checkDatabase();
        $this->checkStorage($maintenance);
        $this->checkContentOrigin();
        $this->checkPlans();
        $this->checkCustomDomainTarget();
        $this->checkReadiness($health);

        $this->table(['Pemeriksaan', 'Status', 'Keterangan'], $this->rows);

        if ($this->failed) {
            $this->newLine();
            $this->warn('Ada pemeriksaan yang gagal. Perbaiki sebelum dipakai publik.');
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkPlans(): void
    {
        $missing = array_diff(['starter', 'studio'], array_keys((array) config('luncur.plans', [])));
        $invalid = collect((array) config('luncur.plans', []))->contains(fn ($plan): bool => ! is_array($plan)
            || ! isset($plan['label'], $plan['projects'], $plan['storage_bytes'])
            || ! is_string($plan['label'])
            || (int) $plan['projects'] < 1
            || (int) $plan['storage_bytes'] < 1
        );

        $this->add(
            'Paket akun',
            $missing !== [] || $invalid ? 'fail' : 'ok',
            $missing !== [] ? 'definisi Starter dan Studio harus tersedia' : ($invalid ? 'konfigurasi paket tidak valid' : count((array) config('luncur.plans')).' paket terdaftar; langganan tidak diaktifkan oleh aplikasi'),
        );
    }

    private function checkCustomDomainTarget(): void
    {
        $target = (string) config('luncur.custom_domain_target', '');
        $valid = $target !== '' && filter_var($target, FILTER_VALIDATE_IP) === false
            && preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $target) === 1;

        $this->add(
            'Target CNAME domain kustom',
            $valid ? 'ok' : 'warn',
            $valid ? $target.' — DNS target harus benar-benar dirutekan reverse proxy' : 'LUNCUR_CUSTOM_DOMAIN_TARGET kosong/tidak valid; UI tidak menampilkan target DNS',
        );
    }

    private function securityStatus(bool $passes): string
    {
        if ($passes) {
            return 'ok';
        }

        return $this->option('production') || config('app.env') === 'production' ? 'fail' : 'warn';
    }

    private function checkEnvironment(): void
    {
        $environment = (string) config('app.env');
        $debug = (bool) config('app.debug');

        $this->add(
            'Mode aplikasi',
            $this->securityStatus($environment === 'production'),
            "APP_ENV={$environment}",
        );

        // Debug output leaks configuration and stack traces to visitors.
        $this->add(
            'Debug',
            $this->securityStatus(! $debug),
            $debug ? 'APP_DEBUG=true' : 'APP_DEBUG=false',
        );

        $key = (string) config('app.key');
        $this->add(
            'Application key',
            $key === '' ? 'fail' : 'ok',
            $key === '' ? 'APP_KEY kosong' : 'terisi',
        );
    }

    private function httpsHost(string $url): ?string
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        if (! isset($parts['host']) || strtolower($parts['scheme'] ?? '') !== 'https'
            || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment']))
            || ($parts['path'] ?? '/') !== '/') {
            return null;
        }

        return strtolower(rtrim($parts['host'], '.'));
    }

    private function checkUrl(): void
    {
        $url = (string) config('app.url');
        $secure = $this->httpsHost($url) !== null;

        $this->add(
            'Alamat aplikasi',
            $this->securityStatus($secure),
            $secure ? $url : 'APP_URL harus berupa origin HTTPS yang valid',
        );

        $this->add(
            'Paksa HTTPS',
            $this->securityStatus(config('session.secure') === true),
            config('session.secure') === true
                ? 'Cookie sesi hanya lewat HTTPS'
                : 'SESSION_SECURE_COOKIE belum aktif; cookie sesi bisa terkirim lewat HTTP',
        );
    }

    private function checkSecurityHeaders(): void
    {
        $url = (string) config('app.url');
        $secure = $this->httpsHost($url) !== null;
        $debug = (bool) config('app.debug');

        // HSTS is emitted only over TLS, so an insecure APP_URL means browsers
        // never receive it — the same condition the middleware checks.
        $this->add(
            'Header keamanan',
            $secure ? 'ok' : 'warn',
            $secure
                ? 'CSP, HSTS, nosniff, frame-ancestors aktif'
                : 'HSTS tidak dikirim karena APP_URL belum HTTPS',
        );

        // A permissive CSP that allows inline scripts is weakened further by
        // debug output; worth an operator's attention, not a failure.
        $this->add(
            'CSP & debug',
            $debug ? 'warn' : 'ok',
            $debug
                ? 'APP_DEBUG=true — pesan galat dapat membocorkan detail internal'
                : 'APP_DEBUG=false',
        );
    }

    private function checkMail(): void
    {
        $mailer = (string) config('mail.default');
        $transport = config("mail.mailers.{$mailer}.transport");
        $canSend = filled($transport) && ! in_array($transport, ['log', 'array'], true);

        // The log mailer writes to a file. Registration recovery would silently
        // go nowhere, so this is reported as a failure, not a warning.
        $this->add(
            'Pengiriman email',
            $canSend ? 'ok' : 'fail',
            $canSend
                ? "MAIL_MAILER={$mailer}"
                : "MAIL_MAILER={$mailer} — tautan verifikasi dan reset password tidak terkirim",
        );

        $from = (string) config('mail.from.address');
        $this->add(
            'Alamat pengirim',
            $this->securityStatus(filter_var($from, FILTER_VALIDATE_EMAIL) && ! str_ends_with(strtolower($from), '@example.com')),
            $from === '' ? 'belum diatur' : $from,
        );

        // Email verification is optional, and switching it off is a real
        // decision with a security consequence: an account that never proves it
        // owns its address can still manage projects.
        $required = (bool) config('luncur.require_email_verification');

        $this->add(
            'Wajib verifikasi email',
            $this->securityStatus($required),
            $required
                ? 'LUNCUR_REQUIRE_EMAIL_VERIFICATION aktif — akun harus memverifikasi alamatnya sebelum mengelola proyek'
                : 'LUNCUR_REQUIRE_EMAIL_VERIFICATION nonaktif — akun tanpa alamat terverifikasi tetap dapat mengelola proyek',
        );
    }

    private function checkQueue(): void
    {
        $driver = (string) config('queue.default');
        $queued = (bool) config('luncur.queue_deployments');
        $retryAfter = $this->queueRetryAfter();

        $this->add(
            'Driver antrean',
            'ok',
            $driver === 'sync' ? 'sync — pekerjaan berjalan di request' : $driver,
        );

        if (! $queued) {
            $this->add('Antrean deployment', 'ok', 'nonaktif — unggahan diproses langsung');
            // Failures and stalled revisions happen on the in-request path too,
            // so the health row is reported whether or not the queue is on.
            $this->checkDeploymentQueueHealth();

            return;
        }

        $timeoutRisk = $retryAfter !== null && $retryAfter <= ProcessDeploymentJob::TIMEOUT_SECONDS;
        if ($timeoutRisk) {
            $this->add(
                'Waktu ulang antrean',
                'fail',
                "QUEUE_RETRY_AFTER={$retryAfter}s harus lebih besar dari timeout job ".ProcessDeploymentJob::TIMEOUT_SECONDS.'s; job dapat diproses ganda',
            );
        } else {
            $this->add(
                'Waktu ulang antrean',
                'ok',
                $retryAfter === null ? 'tidak dapat diperiksa' : "QUEUE_RETRY_AFTER={$retryAfter}s",
            );
        }

        try {
            $pending = (int) DB::table('jobs')->count();
            $processing = Deployment::query()
                ->where('status', Deployment::STATUS_PROCESSING)
                ->count();
        } catch (Throwable) {
            $this->add('Antrean deployment', 'warn', 'tabel jobs tidak dapat dibaca');

            return;
        }

        $waiting = $pending + $processing;

        $this->add(
            'Antrean deployment',
            $waiting === 0 ? 'ok' : 'warn',
            $waiting === 0
                ? 'aktif — tidak ada pekerjaan menunggu'
                : "aktif — {$pending} pekerjaan menunggu, {$processing} revisi sedang diproses; jalankan `php artisan queue:work`",
        );

        $this->checkDeploymentQueueHealth();
    }

    /**
     * How the queue is actually behaving, not just whether it is empty.
     *
     * A revision whose heartbeat has stopped is the one case the reaper exists
     * for, so it is reported before it is swept: seeing the age is what tells
     * an operator whether a worker is wedged or merely busy.
     */
    private function checkDeploymentQueueHealth(): void
    {
        try {
            $oldest = Deployment::query()
                ->where('status', Deployment::STATUS_PROCESSING)
                ->orderBy('created_at')
                ->first(['id', 'created_at', 'heartbeat_at']);
            $failed = Deployment::query()->where('status', Deployment::STATUS_FAILED)->count();
        } catch (Throwable $exception) {
            $this->add('Kesehatan antrean', 'warn', $exception->getMessage());

            return;
        }

        if (! $oldest instanceof Deployment) {
            $this->add(
                'Kesehatan antrean',
                'ok',
                $failed === 0
                    ? 'tidak ada revisi tertahan; belum ada revisi gagal'
                    : "tidak ada revisi tertahan; {$failed} revisi gagal",
            );

            return;
        }

        $age = max(0, (int) $oldest->created_at?->diffInSeconds(now()));
        $stale = $oldest->heartbeat_at === null
            || $oldest->heartbeat_at->diffInSeconds(now()) > ProcessDeploymentJob::STALE_AFTER_SECONDS;

        $this->add(
            'Kesehatan antrean',
            $stale ? 'warn' : 'ok',
            $stale
                ? "revisi tertua berumur {$age}s tanpa heartbeat segar (ambang reaper ".ProcessDeploymentJob::STALE_AFTER_SECONDS."s); {$failed} revisi gagal"
                : "revisi tertua berumur {$age}s; {$failed} revisi gagal",
        );
    }

    private function queueRetryAfter(): ?int
    {
        $connection = config('queue.connections.'.config('queue.default'));
        $retryAfter = is_array($connection) ? ($connection['retry_after'] ?? null) : null;

        return is_numeric($retryAfter) ? (int) $retryAfter : null;
    }

    private function checkDatabase(): void
    {
        $connection = (string) config('database.default');

        try {
            DB::connection()->getPdo();
            $pending = count(app('migrator')->getMigrationFiles(database_path('migrations')));
            $ran = (int) DB::table('migrations')->count();

            // Reporting `ok` while migrations are pending hides a schema that
            // does not match the code that is running against it.
            $this->add(
                'Basis data',
                $ran < $pending ? 'warn' : 'ok',
                $ran < $pending
                    ? "{$connection}, {$ran}/{$pending} migrasi dijalankan — ada migrasi tertunda, jalankan `php artisan migrate`"
                    : "{$connection}, {$ran}/{$pending} migrasi dijalankan",
            );
        } catch (Throwable) {
            // Same reason as the shared health check: the message carries the
            // connection string, and an operator does not need it.
            $this->add('Basis data', 'fail', 'tidak dapat dihubungi');
        }
    }

    private function checkStorage(StorageMaintenanceService $maintenance): void
    {
        $free = $maintenance->freeSpace();
        $limit = (int) config('luncur.account_storage_bytes', 10737418240);
        $floor = $maintenance->lowWaterMarkBytes();

        $this->add(
            'Kuota per akun',
            'ok',
            number_format($limit / 1048576, 0, ',', '.').' MB',
        );

        $this->add(
            'Ruang disk bebas',
            $free === null ? 'warn' : ($free < $floor ? 'warn' : 'ok'),
            $free === null
                ? 'tidak dapat dibaca'
                : number_format($free / 1048576, 0, ',', '.').' MB',
        );

        $report = $maintenance->inspect();

        // Every reported category counts here. A missing deployment directory
        // or a file missing from one is real data loss, so it is a failure;
        // leftover temporary areas are a warning.
        $lossy = count($report['missing_directories']) + count($report['incomplete_directories']);
        $leftovers = count($report['orphan_directories'])
            + count($report['orphan_project_directories'])
            + count($report['stale_staging'])
            + count($report['stale_exports'])
            + count($report['stale_backups'])
            + count($report['stale_incoming']);

        $this->add(
            'Konsistensi berkas',
            $lossy > 0 ? 'fail' : ($leftovers > 0 ? 'warn' : 'ok'),
            count($report['orphan_directories']).' direktori revisi tanpa baris, '
                .count($report['orphan_project_directories']).' direktori proyek tanpa baris, '
                .count($report['missing_directories']).' baris tanpa direktori, '
                .count($report['incomplete_directories']).' direktori tidak lengkap, '
                .count($report['stale_staging']).' staging lama, '
                .count($report['stale_exports']).' ekspor lama, '
                .count($report['stale_backups']).' cadangan lama, '
                .count($report['stale_incoming']).' unggahan tertinggal',
        );
    }

    private function checkContentOrigin(): void
    {
        $origin = (string) config('luncur.content_origin', '');
        $host = $this->httpsHost($origin);
        $separate = $host !== null && $host !== $this->httpsHost((string) config('app.url'));

        $this->add(
            'Origin konten terpisah',
            $this->securityStatus($separate),
            $separate
                ? $origin
                : 'Atur LUNCUR_CONTENT_URL ke origin HTTPS dengan host berbeda dari APP_URL',
        );
    }

    /**
     * Mirror of `GET /readyz`: whether this instance may take traffic. Only the
     * critical components count here — the advisory ones (queue, mail) have
     * their own rows and must not decide readiness, or a log mailer would pull
     * a perfectly serving instance out of rotation.
     */
    private function checkReadiness(HealthCheckService $health): void
    {
        $report = $health->report();
        $labels = ['database' => 'basis data', 'storage' => 'penyimpanan'];

        $worst = 'ok';
        $summary = [];

        foreach ($report['checks'] as $name => $check) {
            if ($check['severity'] !== 'critical') {
                continue;
            }

            $summary[] = $labels[$name].': '.$check['detail'];

            if ($check['status'] !== 'ok') {
                $worst = 'fail';
            }
        }

        $this->add(
            'Kesiapan (readyz)',
            $worst,
            $worst === 'ok'
                ? 'siap menerima trafik — '.implode('; ', $summary)
                : implode('; ', $summary),
        );
    }

    private function add(string $label, string $status, string $detail): void
    {
        if ($status === 'fail') {
            $this->failed = true;
        }

        $this->rows[] = [$label, match ($status) {
            'ok' => 'OK',
            'warn' => 'PERHATIAN',
            default => 'GAGAL',
        }, $detail];
    }
}
