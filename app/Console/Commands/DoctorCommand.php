<?php

namespace App\Console\Commands;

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
    protected $signature = 'luncur:doctor';

    protected $description = 'Report production readiness of this Luncur installation';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    private bool $failed = false;

    public function handle(StorageMaintenanceService $maintenance): int
    {
        $this->checkEnvironment();
        $this->checkUrl();
        $this->checkMail();
        $this->checkQueue();
        $this->checkDatabase();
        $this->checkStorage($maintenance);
        $this->checkContentOrigin();

        $this->table(['Pemeriksaan', 'Status', 'Keterangan'], $this->rows);

        if ($this->failed) {
            $this->newLine();
            $this->warn('Ada pemeriksaan yang gagal. Perbaiki sebelum dipakai publik.');
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkEnvironment(): void
    {
        $environment = (string) config('app.env');
        $debug = (bool) config('app.debug');

        $this->add(
            'Mode aplikasi',
            $environment === 'production' ? 'ok' : 'warn',
            "APP_ENV={$environment}",
        );

        // Debug output leaks configuration and stack traces to visitors.
        $this->add(
            'Debug',
            $debug ? ($environment === 'production' ? 'fail' : 'warn') : 'ok',
            $debug ? 'APP_DEBUG=true' : 'APP_DEBUG=false',
        );

        $key = (string) config('app.key');
        $this->add(
            'Application key',
            $key === '' ? 'fail' : 'ok',
            $key === '' ? 'APP_KEY kosong' : 'terisi',
        );
    }

    private function checkUrl(): void
    {
        $url = (string) config('app.url');
        $secure = str_starts_with($url, 'https://');

        $this->add(
            'Alamat aplikasi',
            $secure ? 'ok' : 'warn',
            $secure ? $url : "{$url} — belum HTTPS",
        );

        $this->add(
            'Paksa HTTPS',
            config('session.secure') === true ? 'ok' : 'warn',
            config('session.secure') === true
                ? 'Cookie sesi hanya lewat HTTPS'
                : 'SESSION_SECURE_COOKIE belum aktif; cookie sesi bisa terkirim lewat HTTP',
        );
    }

    private function checkMail(): void
    {
        $mailer = (string) config('mail.default');

        // The log mailer writes to a file. Registration recovery would silently
        // go nowhere, so this is reported as a failure, not a warning.
        $this->add(
            'Pengiriman email',
            $mailer === 'log' || $mailer === 'array' ? 'fail' : 'ok',
            $mailer === 'log' || $mailer === 'array'
                ? "MAIL_MAILER={$mailer} — tautan verifikasi dan reset password tidak terkirim"
                : "MAIL_MAILER={$mailer}",
        );

        $from = (string) config('mail.from.address');
        $this->add(
            'Alamat pengirim',
            $from === '' || str_ends_with($from, 'example.com') ? 'warn' : 'ok',
            $from === '' ? 'belum diatur' : $from,
        );
    }

    private function checkQueue(): void
    {
        $driver = (string) config('queue.default');
        $queued = (bool) config('luncur.queue_deployments');

        $this->add(
            'Driver antrean',
            'ok',
            $driver === 'sync' ? 'sync — pekerjaan berjalan di request' : $driver,
        );

        if (! $queued) {
            $this->add('Antrean deployment', 'ok', 'nonaktif — unggahan diproses langsung');

            return;
        }

        // Turning the queue on without a worker leaves every upload stuck in
        // `processing`, so an unwatched queue is worse than no queue.
        $pending = 0;
        try {
            $pending = (int) DB::table('jobs')->count();
        } catch (Throwable) {
            $this->add('Antrean deployment', 'warn', 'tabel jobs tidak dapat dibaca');

            return;
        }

        $this->add(
            'Antrean deployment',
            'warn',
            "aktif — {$pending} pekerjaan menunggu; jalankan `php artisan queue:work`",
        );
    }

    private function checkDatabase(): void
    {
        $connection = (string) config('database.default');

        try {
            DB::connection()->getPdo();
            $pending = count(app('migrator')->getMigrationFiles(database_path('migrations')));
            $ran = (int) DB::table('migrations')->count();

            $this->add('Basis data', 'ok', "{$connection}, {$ran}/{$pending} migrasi dijalankan");
        } catch (Throwable $exception) {
            $this->add('Basis data', 'fail', $exception->getMessage());
        }
    }

    private function checkStorage(StorageMaintenanceService $maintenance): void
    {
        $free = $maintenance->freeSpace();
        $limit = (int) config('luncur.account_storage_bytes', 1073741824);

        $this->add(
            'Kuota per akun',
            'ok',
            number_format($limit / 1048576, 0, ',', '.').' MB',
        );

        $this->add(
            'Ruang disk bebas',
            $free === null ? 'warn' : ($free < $limit * 2 ? 'warn' : 'ok'),
            $free === null
                ? 'tidak dapat dibaca'
                : number_format($free / 1048576, 0, ',', '.').' MB',
        );

        $report = $maintenance->inspect();

        $this->add(
            'Konsistensi berkas',
            $report['orphan_directories'] === [] && $report['missing_directories'] === [] ? 'ok' : 'warn',
            count($report['orphan_directories']).' direktori tanpa baris, '
                .count($report['missing_directories']).' baris tanpa direktori',
        );
    }

    private function checkContentOrigin(): void
    {
        $origin = (string) config('luncur.content_origin', '');

        if ($origin === '') {
            $this->add(
                'Origin konten terpisah',
                'warn',
                'belum diatur — konten dan aplikasi berbagi origin; sandbox tetap memisahkan eksekusi',
            );

            return;
        }

        $this->add(
            'Origin konten terpisah',
            str_starts_with($origin, 'https://') ? 'ok' : 'warn',
            str_starts_with($origin, 'https://')
                ? $origin
                : "{$origin} — perlu HTTPS dan reverse proxy ke aplikasi ini",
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
