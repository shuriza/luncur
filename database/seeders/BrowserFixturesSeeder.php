<?php

namespace Database\Seeders;

use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAccessService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use ZipArchive;

/**
 * Deterministic data for the browser tests.
 *
 * The browser suite drives a real server, so it needs a real account and a real
 * published site — the same path a customer takes. It is seeded into a
 * dedicated database (see `tests/browser/server.mjs`), never the development
 * one, so running the suite cannot disturb local data.
 *
 * It refuses every environment except local and testing: it creates a verified
 * account with a published password and replaces whichever project holds the
 * fixture slug, which on a real installation could belong to a customer.
 */
class BrowserFixturesSeeder extends Seeder
{
    public const EMAIL = 'browser@example.com';

    public const PASSWORD = 'password';

    public const PROJECT_SLUG = 'browser-fixture';

    public const CUSTOM_HOST = 'www.browser-fixture.test';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('BrowserFixturesSeeder hanya boleh dijalankan di lingkungan local/testing, bukan produksi.');
        }

        $owner = User::query()->firstOrCreate(
            ['email' => self::EMAIL],
            [
                'name' => 'Browser Fixture',
                'email_verified_at' => now(),
                'password' => self::PASSWORD,
                'plan' => 'legacy',
            ],
        );

        // Idempotent: a re-run replaces the fixture project rather than piling
        // up copies with suffixed slugs.
        $existing = Project::query()->where('slug', self::PROJECT_SLUG)->first();
        if ($existing instanceof Project) {
            app(ProjectService::class)->purge($existing);
        }

        $project = app(ProjectService::class)->create($owner, 'Browser Fixture', self::PROJECT_SLUG);

        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->siteArchive());

        app(ProjectReleaseService::class)->publish(
            $project->refresh(),
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null],
            $project->lock_version,
        );

        $access = app(ProjectAccessService::class);
        $domain = $access->addDomain($project, $owner, self::CUSTOM_HOST);
        $access->verifyDomain($project, $owner, $domain->id, [$domain->verificationRecord()['value']]);

        // The project is addressed by its ULID, which no run can predict, so it
        // is published for the suite rather than hard-coded into a spec.
        file_put_contents(
            storage_path('framework/browser-fixtures.json'),
            json_encode([
                'email' => self::EMAIL,
                'password' => self::PASSWORD,
                'slug' => self::PROJECT_SLUG,
                'projectId' => $project->id,
                'customHost' => self::CUSTOM_HOST,
            ], JSON_PRETTY_PRINT),
        );

        $this->command->info('Fixture browser siap: '.self::EMAIL.' / '.self::PASSWORD.' di /s/'.self::PROJECT_SLUG.'/');
    }

    private function siteArchive(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-browser-');

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', <<<'HTML'
            <!doctype html>
            <html lang="id">
            <head><meta charset="utf-8"><title>Fixture</title><link rel="stylesheet" href="theme.css"></head>
            <body><h1 id="fixture">Fixture content</h1></body>
            </html>
            HTML);
        $zip->addFromString('theme.css', '@import "/palette.css";');
        $zip->addFromString('palette.css', '#fixture { color: rgb(23, 91, 147); }');
        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }
}
