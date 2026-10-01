<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAccessService;
use App\Services\ProjectBackupService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\SiteReadinessService;
use App\Services\StorageMaintenanceService;
use App\Services\StorageQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers the release, sharing, quota, and maintenance behaviour added on top of
 * the core deployment workflow.
 */
class ReleaseAndAccessTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-release-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    private function makeProject(User $owner, string $name, string $slug): Project
    {
        return app(ProjectService::class)->create($owner, $name, $slug);
    }

    private function htmlUpload(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-html-');
        file_put_contents($path, $contents);

        return new UploadedFile($path, 'index.html', 'text/html', UPLOAD_ERR_OK, true);
    }

    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    private function publish(Project $project, User $actor): void
    {
        $project->refresh();

        app(ProjectReleaseService::class)->publish(
            project: $project,
            actor: $actor,
            deployment: $project->workingDeployment,
            configuration: ['routing' => 'static', 'not_found' => null],
            expectedVersion: $project->lock_version,
        );
    }

    /**
     * @param  array{routing: string, not_found: string|null}  $configuration
     */
    private function publishConfiguration(Project $project, User $actor, Deployment $deployment, array $configuration): void
    {
        app(ProjectReleaseService::class)->publish(
            project: $project->refresh(),
            actor: $actor,
            deployment: $deployment,
            configuration: $configuration,
            expectedVersion: $project->lock_version,
        );
    }

    /**
     * A share is pinned to a revision, so it is also pinned to the rules that
     * revision was published with. Taking them from the project's current
     * configuration made an old static revision start serving the SPA shell.
     */
    public function test_a_share_uses_the_configuration_of_the_revision_it_is_pinned_to(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Pin statis', 'pin-statis');
        $service = app(SiteDeploymentService::class);
        $static = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Statis</h1>',
            '404.html' => '<h1>Tidak ada halaman</h1>',
        ]));
        $this->publishConfiguration($project, $owner, $static, ['routing' => 'static', 'not_found' => '404.html']);

        $share = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $static->id,
            label: null,
            ttlDays: null,
        );

        // The project moves on: a newer revision is published as a SPA.
        $spa = $service->deployUpload($project, $owner, $this->zipUpload(['index.html' => '<h1>SPA</h1>']));
        $this->publishConfiguration($project, $owner, $spa, ['routing' => 'spa', 'not_found' => null]);

        $token = $share['token'];

        // The pinned revision is static, so an unknown path is answered by its
        // own 404 document rather than by the SPA shell of another revision.
        $this->get('/sh/'.$token.'/halaman-hilang')
            ->assertNotFound()
            ->assertSee('Tidak ada halaman')
            ->assertDontSee('Statis');
        $this->get('/sh/'.$token.'/')->assertOk()->assertSee('Statis');
    }

    /**
     * The other direction of the same rule: a revision that captured a 404
     * document keeps serving it after the project stops configuring one.
     */
    public function test_a_share_keeps_the_not_found_document_captured_with_its_revision(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Pin 404', 'pin-404');
        $service = app(SiteDeploymentService::class);
        $withDocument = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Halaman</h1>',
            '404.html' => '<h1>Tidak ada halaman</h1>',
        ]));
        $this->publishConfiguration($project, $owner, $withDocument, ['routing' => 'static', 'not_found' => '404.html']);

        $share = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $withDocument->id,
            label: null,
            ttlDays: null,
        );

        $bare = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Tanpa dokumen 404</h1>'));
        $this->publishConfiguration($project, $owner, $bare, ['routing' => 'static', 'not_found' => null]);

        $this->get('/sh/'.$share['token'].'/halaman-hilang')
            ->assertNotFound()
            ->assertSee('Tidak ada halaman');
    }

    /**
     * The versioned asset URL and the owner preview capability are pinned to a
     * revision too, so they follow the same rule.
     */
    public function test_versioned_and_capability_urls_use_the_pinned_revisions_configuration(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Pin versi', 'pin-versi');
        $service = app(SiteDeploymentService::class);
        $static = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Statis</h1>',
            '404.html' => '<h1>Tidak ada halaman</h1>',
        ]));
        $this->publishConfiguration($project, $owner, $static, ['routing' => 'static', 'not_found' => '404.html']);

        $spa = $service->deployUpload($project, $owner, $this->zipUpload(['index.html' => '<h1>SPA</h1>']));
        $this->publishConfiguration($project, $owner, $spa, ['routing' => 'spa', 'not_found' => null]);

        $this->actingAs($owner)
            ->get('/v/'.$project->id.'/'.$static->id.'/halaman-hilang')
            ->assertNotFound()
            ->assertSee('Tidak ada halaman')
            ->assertDontSee('Statis');

        $capability = $this->actingAs($owner)
            ->get(route('deployments.preview', [$project, $static]))
            ->assertRedirect();
        $prefix = parse_url($capability->headers->get('Location'), PHP_URL_PATH);

        $this->get(rtrim($prefix, '/').'/halaman-hilang')
            ->assertNotFound()
            ->assertSee('Tidak ada halaman')
            ->assertDontSee('Statis');
    }

    /**
     * A 404 is not a visit, and a page is a visit even when it has an
     * extension: counting happened before the response was known and treated
     * `.html` as an asset, so a missing page counted and a multi-page share
     * under-counted.
     */
    public function test_a_share_counts_only_documents_that_were_served(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Kunjungan', 'kunjungan-berkas');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<link rel="stylesheet" href="/gaya.css"><h1>Hai</h1>',
            'tentang.html' => '<h1>Tentang</h1>',
            'gaya.css' => 'body{}',
        ]));

        $share = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $deployment->id,
            label: null,
            ttlDays: 7,
        );
        $token = $share['token'];
        $record = $share['share'];

        $this->get('/sh/'.$token.'/halaman-hilang')->assertNotFound();
        $this->assertSame(0, $record->fresh()->access_count);
        $this->assertNull($record->fresh()->last_accessed_at);

        // A stylesheet is part of the page view, not a view of its own.
        $this->get('/sh/'.$token.'/')->assertOk();
        $this->get('/sh/'.$token.'/gaya.css')->assertOk();
        $this->assertSame(1, $record->fresh()->access_count);
        $this->assertNotNull($record->fresh()->last_accessed_at);

        // A second page of the same share is a second visit.
        $this->get('/sh/'.$token.'/tentang.html')->assertOk();
        $this->assertSame(2, $record->fresh()->access_count);
    }

    /**
     * The increment is a single UPDATE, so a view counted from a stale model
     * instance cannot write back the value it read and lose a concurrent view.
     */
    public function test_a_share_visit_is_counted_atomically(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Atomik', 'atomik');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Hai</h1>'));
        $access = app(ProjectAccessService::class);

        $share = $access->share(
            project: $project,
            actor: $owner,
            deploymentId: $deployment->id,
            label: null,
            ttlDays: null,
        )['share'];

        // Two views that read the row before either wrote it: a read-modify-write
        // would write back the count both of them read, losing one visit.
        $first = $share->fresh();
        $second = $share->fresh();
        $access->countVisit($first);
        $access->countVisit($second);

        $this->assertSame(2, $share->fresh()->access_count);
    }

    /**
     * A release captures the serving configuration, so restoring it restores the
     * behaviour that belonged to that content.
     */
    public function test_a_release_keeps_its_own_serving_configuration(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Routing', 'routing');
        app(SiteDeploymentService::class)->deployUpload(
            $project, $owner, $this->zipUpload([
                'index.html' => '<h1>Home</h1>',
                'app.js' => 'console.log("spa")',
            ]),
        );

        $this->publish($project, $owner);
        $project->refresh();

        $this->get('/s/routing/unknown-route')->assertNotFound();

        app(ProjectReleaseService::class)->reconfigure(
            project: $project,
            actor: $owner,
            configuration: ['routing' => 'spa', 'not_found' => null],
            expectedVersion: $project->lock_version,
        );

        // SPA mode serves the shell for extensionless paths, but never for assets.
        $this->get('/s/routing/unknown-route')->assertOk()->assertSee('Home');
        $this->get('/s/routing/missing.js')->assertNotFound();
        $this->get('/s/routing/')->assertOk()->assertSee('Home');
    }

    public function test_a_custom_not_found_document_is_served_with_404_status(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Notfound', 'notfound');
        app(SiteDeploymentService::class)->deployUpload(
            $project, $owner, $this->zipUpload([
                'index.html' => '<h1>Home</h1>',
                '404.html' => '<h1>Tidak ditemukan</h1>',
            ]),
        );
        $this->publish($project, $owner);
        $project->refresh();

        app(ProjectReleaseService::class)->reconfigure(
            project: $project,
            actor: $owner,
            configuration: ['routing' => 'static', 'not_found' => '404.html'],
            expectedVersion: $project->lock_version,
        );

        $this->get('/s/notfound/hilang')->assertNotFound()->assertSee('Tidak ditemukan');
    }

    public function test_reconfigure_rejects_a_missing_not_found_document(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Bad404', 'bad404');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Home</h1>'));
        $this->publish($project, $owner);
        $project->refresh();

        $this->actingAs($owner)
            ->post(route('projects.configuration', $project), [
                'routing' => 'static',
                'not_found' => 'tidak-ada.html',
                'base_version' => $project->lock_version,
            ])
            ->assertSessionHasErrors('configuration');
    }

    /**
     * A share is pinned to one deployment, revocable, and never exposes another
     * revision even when a newer one exists.
     */
    public function test_a_share_is_pinned_revocable_and_read_only(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Bagikan', 'bagikan');
        $first = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Pertama</h1>'));
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Kedua</h1>'));

        $result = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $first->id,
            label: 'Untuk klien',
            ttlDays: 7,
        );

        $url = route('shares.show', $result['token']);
        $this->get($url)->assertOk()->assertSee('Pertama')->assertDontSee('Kedua');
        $this->assertSame('active', $result['share']->fresh()->status());
        $this->assertSame(1, $result['share']->fresh()->access_count);

        app(ProjectAccessService::class)->revokeShare($project, $owner, $result['share']->id);

        $this->get($url)->assertNotFound();
    }

    public function test_an_expired_share_stops_working(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Kedaluwarsa', 'kedaluwarsa');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Hai</h1>'));

        $result = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $deployment->id,
            label: null,
            ttlDays: 1,
        );

        $this->get(route('shares.show', $result['token']))->assertOk();

        $this->travel(2)->days();

        $this->get(route('shares.show', $result['token']))->assertNotFound();
    }

    public function test_a_share_from_another_project_cannot_be_created(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Satu', 'satu');
        $other = $this->makeProject($owner, 'Dua', 'dua');
        $foreign = app(SiteDeploymentService::class)->deployUpload($other, $owner, $this->htmlUpload('<h1>Lain</h1>'));

        $this->actingAs($owner)
            ->post(route('shares.store', $project), ['deployment_id' => $foreign->id])
            ->assertSessionHasErrors('deployment');
    }

    /**
     * A domain is only active after its TXT record is observed; guessing cannot
     * activate it.
     */
    public function test_a_domain_needs_an_observed_verification_record(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Domain', 'domain');

        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'contoh.test');
        $expected = $domain->verificationRecord()['value'];

        $this->assertSame('pending', $domain->status);
        $this->assertNull(app(ProjectAccessService::class)->resolveHost('contoh.test'));

        try {
            app(ProjectAccessService::class)->verifyDomain($project, $owner, $domain->id, ['luncur-verify=salah']);
            $this->fail('Verification should reject a wrong record.');
        } catch (ValidationException) {
            // expected
        }

        $verified = app(ProjectAccessService::class)->verifyDomain($project, $owner, $domain->id, [$expected]);
        $this->assertSame('verified', $verified->status);
    }

    public function test_a_duplicate_domain_is_rejected_across_projects(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Satu', 'satu');
        $other = $this->makeProject($owner, 'Dua', 'dua');

        app(ProjectAccessService::class)->addDomain($project, $owner, 'sama.test');

        $this->actingAs($owner)
            ->post(route('domains.store', $other), ['host' => 'sama.test'])
            ->assertSessionHasErrors('host');
    }

    /**
     * A token is scoped, revocable, and cannot deploy after revocation.
     */
    public function test_an_api_token_is_scoped_and_revocable(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'API', 'api-project');
        $project->refresh();

        $result = app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: $project,
            name: 'CI',
            scopes: [ApiToken::SCOPE_DEPLOY],
            ttlDays: 30,
        );

        $plaintext = $result['plaintext'];
        $this->assertStringStartsWith('lnc_', $plaintext);
        $this->assertDatabaseMissing('api_tokens', ['token_hash' => $plaintext]);

        // Read scope is absent, so the read endpoint must refuse.
        $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->getJson('/api/projects/'.$project->id)
            ->assertForbidden();

        $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Dari CI</h1>'),
                'idempotency_key' => 'build-1',
            ])
            ->assertCreated();

        $project->refresh();
        $this->assertSame(1, $project->deployments()->count());

        // The same key with the same payload replays instead of duplicating.
        $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Dari CI</h1>'),
                'idempotency_key' => 'build-1',
            ])
            ->assertOk();

        $this->assertSame(1, $project->deployments()->count());

        app(ProjectAccessService::class)->revokeToken($owner, $result['token']->id);

        $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Setelah cabut</h1>'),
            ])
            ->assertUnauthorized();
    }

    public function test_a_token_scoped_to_another_project_cannot_deploy_here(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Satu', 'satu');
        $other = $this->makeProject($owner, 'Dua', 'dua');

        $result = app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: $other,
            name: 'Lain',
            scopes: [ApiToken::SCOPE_DEPLOY],
            ttlDays: null,
        );

        $this->withHeader('Authorization', 'Bearer '.$result['plaintext'])
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Bukan haknya</h1>'),
            ])
            ->assertForbidden();
    }

    public function test_a_missing_or_invalid_token_is_rejected(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Tanpa', 'tanpa');

        $this->getJson('/api/projects/'.$project->id)->assertUnauthorized();
        $this->withHeader('Authorization', 'Bearer lnc_tidakada')
            ->getJson('/api/projects/'.$project->id)
            ->assertUnauthorized();
    }

    /**
     * A portable backup round-trips content and never restores ownership,
     * tokens, or share links.
     */
    public function test_a_backup_round_trips_content_without_credentials(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Cadangan', 'cadangan');
        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project, $owner, $this->zipUpload([
                'index.html' => '<h1>Isi asli</h1>',
                'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
                'catatan.txt' => '',
            ]),
        );

        app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: $project,
            name: 'Jangan ikut',
            scopes: [ApiToken::SCOPE_DEPLOY],
            ttlDays: null,
        );

        $archive = app(ProjectBackupService::class)->export($project, $deployment);
        $this->assertFileExists($archive);

        $importer = User::factory()->create();
        $imported = app(ProjectBackupService::class)->import(
            $importer,
            new UploadedFile($archive, 'backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
        );

        $this->assertSame($importer->id, $imported->user_id);
        $this->assertNull($imported->published_release_id);
        $this->assertSame(
            '<h1>Isi asli</h1>',
            File::get(app(SiteDeploymentService::class)->directory($imported, $imported->workingDeployment).'/index.html'),
        );
        $this->assertSame(0, $imported->previewShares()->count());
        $this->assertSame(0, $importer->apiTokens()->count());

        File::delete($archive);
    }

    /**
     * A backup carries the serving configuration, so an imported site resumes
     * with the routing it was exported with instead of the installation default.
     */
    public function test_a_backup_round_trips_the_serving_configuration(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Konfig', 'konfig');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Shell</h1>',
            '404.html' => '<h1>Tidak ada</h1>',
        ]));

        app(ProjectReleaseService::class)->publish(
            project: $project->refresh(),
            actor: $owner,
            deployment: $deployment,
            configuration: ['routing' => 'spa', 'not_found' => '404.html'],
            expectedVersion: $project->lock_version,
        );

        $archive = app(ProjectBackupService::class)->export($project->refresh(), $deployment);
        $importer = User::factory()->create();

        $imported = app(ProjectBackupService::class)->import(
            $importer,
            new UploadedFile($archive, 'backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
        );

        $this->actingAs($importer)
            ->post(route('deployments.publish', [$imported, $imported->working_deployment_id]), [
                'base_version' => $imported->lock_version,
            ])
            ->assertSessionHasNoErrors();
        $this->get('/s/'.$imported->slug.'/deep-link')->assertOk()->assertSee('Shell');
        $this->get('/s/'.$imported->slug.'/missing.js')->assertNotFound()->assertSee('Tidak ada');

        File::delete($archive);
    }

    /**
     * Extraction is bounded before it runs, not after.
     */
    public function test_a_backup_larger_than_the_extraction_limit_is_refused(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Besar', 'besar');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Kecil</h1>'));

        $archive = app(ProjectBackupService::class)->export($project, $deployment);
        $manifest = json_decode(
            (string) file_get_contents('zip://'.str_replace('\\', '/', $archive).'#luncur-backup.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        // Declare an entry far past the ceiling; the guard must read the archive
        // before it writes anything to disk.
        $zip = new ZipArchive;
        $zip->open($archive);
        $manifest['files'][] = ['path' => 'raksasa.bin', 'size' => PHP_INT_MAX, 'sha256' => str_repeat('a', 64)];
        $zip->addFromString('luncur-backup.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();

        $importer = User::factory()->create();

        try {
            app(ProjectBackupService::class)->import(
                $importer,
                new UploadedFile($archive, 'backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
            );
            $this->fail('An oversized backup must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('backup', $exception->errors());
        }

        $this->assertSame(0, $importer->projects()->count());
        File::delete($archive);
    }

    /**
     * The manifest decides which paths get written, so it obeys the same rule
     * the deployment importer applies to an archive.
     *
     * Without it, `a` and `a/b` in one manifest were written in whatever order
     * the archive listed them and surfaced as a raw filesystem error rather
     * than a validation message.
     */
    public function test_a_backup_manifest_with_a_file_and_directory_collision_is_refused(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Bentrok', 'bentrok');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Isi</h1>'));

        $archive = app(ProjectBackupService::class)->export($project, $deployment);
        $zip = new ZipArchive;
        $zip->open($archive);
        $manifest = json_decode(
            (string) $zip->getFromName('luncur-backup.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        // A file that is also a directory prefix. The bytes are really in the
        // archive and the entry really matches them, so the path rule is the
        // only thing that can refuse this import.
        $bytes = '<p>anak</p>';
        $manifest['files'][] = ['path' => 'index.html/child.html', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        $zip->addFromString('files/index.html/child.html', $bytes);
        $zip->addFromString('luncur-backup.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();

        $importer = User::factory()->create();

        try {
            app(ProjectBackupService::class)->import(
                $importer,
                new UploadedFile($archive, 'backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
            );
            $this->fail('A manifest that lists a file and a directory prefix must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('backup', $exception->errors());
        }

        $this->assertSame(0, $importer->projects()->count());
        File::delete($archive);
    }

    public function test_a_backup_manifest_with_a_windows_device_name_is_refused(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Perangkat', 'perangkat');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Isi</h1>'));

        $archive = app(ProjectBackupService::class)->export($project, $deployment);
        $zip = new ZipArchive;
        $zip->open($archive);
        $manifest = json_decode(
            (string) $zip->getFromName('luncur-backup.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $bytes = 'nama perangkat';
        $manifest['files'][] = ['path' => 'LPT1.txt', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        $zip->addFromString('files/LPT1.txt', $bytes);
        $zip->addFromString('luncur-backup.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();

        $importer = User::factory()->create();

        try {
            app(ProjectBackupService::class)->import(
                $importer,
                new UploadedFile($archive, 'backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
            );
            $this->fail('A device name must be refused the way the deployment importer refuses it.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('backup', $exception->errors());
        }

        $this->assertSame(0, $importer->projects()->count());
        File::delete($archive);
    }

    /**
     * An imported 404 document must exist in the archive that carries it.
     */
    public function test_an_imported_not_found_document_must_be_part_of_the_archive(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hilang', 'hilang');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Isi</h1>'));

        $archive = app(ProjectBackupService::class)->export($project, $deployment);
        $zip = new ZipArchive;
        $zip->open($archive);
        $manifest = json_decode(
            (string) $zip->getFromName('luncur-backup.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $manifest['configuration'] = ['routing' => 'static', 'not_found' => 'tidak-ada.html'];
        $zip->addFromString('luncur-backup.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();

        $imported = app(ProjectBackupService::class)->import(
            User::factory()->create(),
            new UploadedFile($archive, 'backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
        );

        $this->assertNull($imported->servingConfiguration()['not_found']);
        File::delete($archive);
    }

    /**
     * A parked upload left behind by a queue that never ran is reported and
     * reclaimed, so it cannot grow storage invisibly.
     */
    public function test_maintenance_reports_and_prunes_parked_uploads(): void
    {
        $owner = User::factory()->create();
        $this->makeProject($owner, 'Antre', 'antre');

        $parked = storage_path('app/private/deployments/incoming/'.str_repeat('b', 26).'-site.zip');
        $recent = storage_path('app/private/deployments/incoming/'.str_repeat('c', 26).'-site.zip');
        File::ensureDirectoryExists(dirname($parked));
        file_put_contents($parked, 'zip');
        file_put_contents($recent, 'zip');
        touch($parked, time() - (3 * 86400));
        touch($recent, time() - 3600);

        $service = app(StorageMaintenanceService::class);
        $reported = array_map(
            static fn (string $path): string => str_replace('\\', '/', $path),
            $service->inspect()['stale_incoming'],
        );
        $this->assertContains(str_replace('\\', '/', $parked), $reported);
        $this->assertNotContains(str_replace('\\', '/', $recent), $reported);

        // A window shorter than the floor still must not delete the recent one: a
        // queued job may be waiting for a worker.
        $service->prune(60);
        $this->assertFileExists($recent);
        $this->assertFileDoesNotExist($parked);
    }

    /**
     * An idempotency key is scoped to a project.
     *
     * One pipeline deploying several sites reuses its own run id as the key. The
     * key was unique per actor, so the second project's request was rejected as
     * a conflicting reuse instead of being recorded separately.
     */
    public function test_an_idempotency_key_can_be_reused_across_projects(): void
    {
        $owner = User::factory()->create();
        $first = $this->makeProject($owner, 'Satu', 'satu');
        $second = $this->makeProject($owner, 'Dua', 'dua');

        $tokens = [];
        foreach ([$first, $second] as $project) {
            $tokens[$project->id] = app(ProjectAccessService::class)->createToken(
                user: $owner,
                project: $project->refresh(),
                name: 'CI',
                scopes: [ApiToken::SCOPE_DEPLOY],
                ttlDays: 30,
            )['plaintext'];
        }

        foreach ([$first, $second] as $project) {
            $this->withHeader('Authorization', 'Bearer '.$tokens[$project->id])
                ->postJson('/api/projects/'.$project->id.'/deployments', [
                    'upload' => $this->htmlUpload('<h1>'.$project->slug.'</h1>'),
                    'idempotency_key' => 'run-42',
                ])
                ->assertCreated();
        }

        $this->assertSame(1, $first->fresh()->deployments()->count());
        $this->assertSame(1, $second->fresh()->deployments()->count());
    }

    public function test_a_backup_with_a_tampered_manifest_is_rejected(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Rusak', 'rusak');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Asli</h1>'));
        $archive = app(ProjectBackupService::class)->export($project, $deployment);

        $tampered = tempnam(sys_get_temp_dir(), 'luncur-tamper-');
        $zip = new ZipArchive;
        $zip->open($archive);
        $manifest = json_decode($zip->getFromName('luncur-backup.json'), true);
        $manifest['files'][0]['sha256'] = str_repeat('0', 64);
        $zip->addFromString('luncur-backup.json', json_encode($manifest));
        $zip->close();
        File::copy($archive, $tampered);

        $this->expectException(ValidationException::class);
        app(ProjectBackupService::class)->import(
            User::factory()->create(),
            new UploadedFile($tampered, 'tampered.zip', 'application/zip', UPLOAD_ERR_OK, true),
        );
    }

    /**
     * Quota accounting covers every revision, and a project in the trash still
     * counts until it is purged.
     */
    public function test_quota_counts_all_revisions_and_trashed_projects(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Kuota', 'kuota');
        $first = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Dua</h1>'));

        $quota = app(StorageQuotaService::class);
        $expected = (int) $project->deployments()->sum('total_size');
        $this->assertSame($expected, $quota->used($owner));
        $this->assertGreaterThan((int) $first->total_size, $quota->used($owner));

        $project->delete();
        $this->assertSame($expected, $quota->used($owner));

        app(ProjectService::class)->purge($project);
        $this->assertSame(0, $quota->used($owner));
    }

    public function test_quota_refuses_work_that_would_exceed_the_limit(): void
    {
        config(['luncur.account_storage_bytes' => 10]);
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Sempit', 'sempit');

        $this->actingAs($owner)
            ->post(route('deployments.store', $project), [
                'upload' => $this->htmlUpload('<h1>Terlalu besar</h1>'),
            ])
            ->assertSessionHasErrors('upload');
    }

    /**
     * Retention proposes candidates and protects anything still referenced.
     */
    public function test_retention_protects_referenced_deployments(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Retensi', 'retensi');
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        $this->publish($project, $owner);
        $second = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Dua</h1>'));

        $plan = app(StorageMaintenanceService::class)->retentionPlan($project->refresh());

        $this->assertSame([], $plan['candidates']);
        $this->assertSame(0, $plan['reclaimable']);
        $this->assertGreaterThanOrEqual(2, $plan['protected']);
        $this->assertTrue($project->deployments()->whereKey($first->id)->exists());
        $this->assertTrue($project->deployments()->whereKey($second->id)->exists());
    }

    public function test_prune_only_removes_unreferenced_staging(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Prune', 'prune');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Ada</h1>'));

        $staging = storage_path('app/private/staging/'.str_repeat('a', 26));
        File::ensureDirectoryExists($staging);
        touch($staging, time() - 7200);

        $result = app(StorageMaintenanceService::class)->prune(3600);

        $this->assertSame(1, $result['removed']);
        $this->assertDirectoryDoesNotExist($staging);
        $this->assertDirectoryExists(app(SiteDeploymentService::class)->directory($project, $deployment));
    }

    public function test_a_suspended_project_stops_being_served_but_keeps_its_files(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Tangguh', 'tangguh');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Hidup</h1>'));
        $this->publish($project, $owner);
        $project->refresh();

        $this->get('/s/tangguh/')->assertOk();

        app(ProjectReleaseService::class)->suspend($project, $owner, 'Dilaporkan menyalahi aturan.');
        $project->refresh();

        $this->get('/s/tangguh/')->assertNotFound();
        $this->assertDirectoryExists(app(SiteDeploymentService::class)->directory($project, $deployment));
        $this->assertFalse($project->isPublished());

        app(ProjectReleaseService::class)->resume($project, $owner);
        $this->get('/s/tangguh/')->assertOk()->assertSee('Hidup');
    }

    public function test_preview_capability_is_withdrawn_after_suspend_and_trash(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Capability', 'capability');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Rahasia</h1>'));
        $this->publish($project, $owner);

        $preview = $this->actingAs($owner)
            ->get(route('projects.preview', $project))
            ->assertRedirect();
        $previewUrl = parse_url($preview->headers->get('Location'), PHP_URL_PATH);

        app(ProjectReleaseService::class)->suspend($project->fresh(), $owner, 'Uji penarikan akses.');
        $this->get($previewUrl)->assertNotFound();

        app(ProjectReleaseService::class)->resume($project->fresh(), $owner);
        $this->actingAs($owner)->delete(route('projects.destroy', $project))->assertRedirect();
        $this->get($previewUrl)->assertNotFound();
    }

    public function test_operator_routes_require_an_allowlisted_email(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $owner = User::factory()->create();
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $project = $this->makeProject($owner, 'Operator', 'operator');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Isi</h1>'));

        $this->actingAs($owner)->get(route('operator.index'))->assertForbidden();
        $this->actingAs($operator)->get(route('operator.index'))->assertOk();

        $this->actingAs($operator)
            ->post(route('operator.suspend', $project), ['reason' => 'Uji coba'])
            ->assertRedirect();

        $this->assertNotNull($project->fresh()->suspended_at);
        $this->assertDatabaseHas('activity_events', ['action' => 'suspend', 'project_id' => $project->id]);
    }

    /**
     * Duplicating a project copies content but keeps the two projects
     * independent.
     */
    public function test_duplicating_a_project_copies_content_independently(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Asal', 'asal');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Asal</h1>'));

        $copy = app(ProjectService::class)->duplicate($project, $owner, 'Salinan');

        $this->assertNotSame($project->id, $copy->id);
        $this->assertNotSame($project->slug, $copy->slug);
        $this->assertNull($copy->published_release_id);
        $this->assertSame(
            '<h1>Asal</h1>',
            File::get(app(SiteDeploymentService::class)->directory($copy, $copy->workingDeployment).'/index.html'),
        );

        // Editing the copy leaves the original alone.
        $copyFile = $copy->workingDeployment->files->firstWhere('path', 'index.html');
        $this->actingAs($owner)->put(route('files.update', [$copy, $copyFile]), [
            'content' => '<h1>Salinan</h1>',
            'base_version' => $copy->fresh()->lock_version,
        ])->assertRedirect();

        $this->assertSame(
            '<h1>Asal</h1>',
            File::get(app(SiteDeploymentService::class)->directory($project->refresh(), $project->workingDeployment).'/index.html'),
        );
    }

    /**
     * A copy resumes with the serving behaviour of its source instead of the
     * installation default, which would put a copied SPA back on static
     * routing the moment it is published.
     */
    public function test_duplicating_a_project_carries_the_serving_configuration(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Spa Asal', 'spa-asal');
        app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload(['index.html' => '<h1>Shell</h1>', 'app.js' => 'void 0;']),
        );
        $this->publish($project, $owner);

        app(ProjectReleaseService::class)->reconfigure(
            project: $project->refresh(),
            actor: $owner,
            configuration: ['routing' => 'spa', 'not_found' => null],
            expectedVersion: $project->lock_version,
        );

        $copy = app(ProjectService::class)->duplicate($project->refresh(), $owner, 'Spa Salinan');

        $this->assertNull($copy->published_release_id);
        $this->assertSame('spa', $copy->servingConfiguration()['routing']);
    }

    /**
     * A slug change keeps the old address reserved and never hands it to
     * another project.
     */
    public function test_changing_a_slug_reserves_the_previous_address(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $this->makeProject($owner, 'Alamat', 'alamat-lama');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Isi</h1>'));
        $this->publish($project, $owner);
        $project->refresh();

        $this->actingAs($owner)
            ->patch(route('projects.update', $project), [
                'slug' => 'alamat-baru',
                'base_version' => $project->lock_version,
            ])
            ->assertRedirect();

        $this->get('/s/alamat-baru/')->assertOk()->assertSee('Isi');
        $this->get('/s/alamat-lama/')->assertNotFound();

        // Another account cannot claim the released address.
        $this->actingAs($other)
            ->post(route('projects.store'), [
                'name' => 'Perebut',
                'slug' => 'alamat-lama',
                'upload' => $this->htmlUpload('<h1>Curi</h1>'),
            ])
            ->assertSessionHasErrors('slug');
    }

    /**
     * Creating and renaming agree on what an address is, so the same request
     * cannot produce two different addresses depending on which path handles
     * it.
     */
    public function test_renaming_normalises_the_address_the_way_creating_does(): void
    {
        $owner = User::factory()->create();

        $created = app(ProjectService::class)->create($owner, 'Buat', 'pola_satu');
        $this->assertSame('pola-satu', $created->slug);

        $project = $this->makeProject($owner, 'Ubah', 'ubah');

        $this->actingAs($owner)
            ->patch(route('projects.update', $project), [
                'slug' => 'pola_dua',
                'base_version' => $project->refresh()->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('pola-dua', $project->refresh()->slug);
        $this->assertDatabaseHas('project_slugs', [
            'slug' => 'pola-dua',
            'project_id' => $project->id,
        ]);
    }

    /**
     * A reserved name is reserved however it is capitalised: `Dashboard`
     * normalises onto the platform's own `dashboard` path.
     */
    public function test_a_reserved_address_is_rejected_regardless_of_case(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Sistem', 'sistem');

        $this->actingAs($owner)
            ->patch(route('projects.update', $project), [
                'slug' => 'Dashboard',
                'base_version' => $project->refresh()->lock_version,
            ])
            ->assertSessionHasErrors('slug');

        $this->assertSame('sistem', $project->refresh()->slug);
    }

    /**
     * The availability check cannot be atomic with the write, so the address
     * can be taken in between. The loser must be told the address is taken, not
     * handed a server error.
     */
    public function test_an_address_claimed_during_the_write_is_reported_as_taken(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $this->makeProject($owner, 'Balapan', 'balapan');
        $competitor = $this->makeProject($other, 'Pesaing', 'pesaing');

        $claimed = false;
        DB::beforeExecuting(function (string $query) use (&$claimed, $competitor): void {
            if ($claimed || ! str_contains($query, 'insert into "project_slugs"')) {
                return;
            }

            $claimed = true;
            DB::table('project_slugs')->insert(['slug' => 'rebutan', 'project_id' => $competitor->id]);
            DB::table('projects')->where('id', $competitor->id)->update(['slug' => 'rebutan']);
        });

        $this->actingAs($owner)
            ->patch(route('projects.update', $project), [
                'slug' => 'rebutan',
                'base_version' => $project->refresh()->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('slug');

        $this->assertSame('balapan', $project->refresh()->slug);
    }

    public function test_reserved_system_slugs_are_rejected(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)
            ->post(route('projects.store'), [
                'name' => 'Sistem',
                'slug' => 'dashboard',
                'upload' => $this->htmlUpload('<h1>X</h1>'),
            ])
            ->assertSessionHasErrors('slug');
    }

    /**
     * A display-name change is a project mutation like any other: it is checked
     * against the version the form was rendered with, and it advances that
     * version so the next stale form is detected as well.
     */
    public function test_a_name_change_honours_the_base_version(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Nama Lama', 'nama-lama');
        $staleVersion = $project->refresh()->lock_version;

        // Another tab moved the project on since this form was rendered.
        Project::whereKey($project->id)->update(['lock_version' => $staleVersion + 1]);

        $this->actingAs($owner)
            ->patch(route('projects.update', $project), [
                'name' => 'Nama Baru',
                'base_version' => $staleVersion,
            ])
            ->assertSessionHasErrors('base_version');

        $project->refresh();
        $this->assertSame('Nama Lama', $project->name);
        $this->assertSame($staleVersion + 1, $project->lock_version);

        $this->actingAs($owner)
            ->patch(route('projects.update', $project), [
                'name' => 'Nama Baru',
                'base_version' => $staleVersion + 1,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $project->refresh();
        $this->assertSame('Nama Baru', $project->name);
        $this->assertSame($staleVersion + 2, $project->lock_version);
    }

    /**
     * The project page must survive a database that still names a file the disk
     * no longer has — the divergence the storage audit exists to report.
     */
    public function test_the_project_page_survives_a_missing_working_file(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hilang', 'hilang');
        $service = app(SiteDeploymentService::class);
        $deployment = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Hilang</h1>'));

        File::delete($service->directory($project, $deployment).'/index.html');

        $this->actingAs($owner)
            ->get(route('projects.show', $project))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('selectedFile.path', 'index.html')
                ->where('selectedFile.content', null));
    }

    /**
     * A file ID from another revision is not actionable.
     */
    public function test_a_file_from_an_older_revision_cannot_be_renamed(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Revisi', 'revisi');
        $service = app(SiteDeploymentService::class);
        $first = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Dua</h1>'));
        $staleFile = $first->files->firstWhere('path', 'index.html');

        $this->actingAs($owner)
            ->patch(route('files.rename', [$project, $staleFile]), [
                'path' => 'lain.html',
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertNotFound();
    }

    /**
     * A batch operation is all-or-nothing: one bad path leaves the revision
     * untouched.
     */
    public function test_a_batch_with_one_invalid_path_changes_nothing(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Batch', 'batch');
        app(SiteDeploymentService::class)->deployUpload(
            $project, $owner, $this->zipUpload([
                'index.html' => '<h1>Home</h1>',
                'a.txt' => 'a',
                'b.txt' => 'b',
            ]),
        );
        $before = $project->fresh()->working_deployment_id;

        $this->actingAs($owner)
            ->post(route('files.batch', $project), [
                'base_version' => $project->fresh()->lock_version,
                'operations' => [
                    ['type' => 'delete', 'path' => 'a.txt'],
                    ['type' => 'delete', 'path' => 'tidak-ada.txt'],
                ],
            ])
            ->assertSessionHasErrors('path');

        $this->assertSame($before, $project->fresh()->working_deployment_id);
        $this->assertSame(1, $project->deployments()->count());
    }

    public function test_batch_update_saves_several_files_as_one_revision(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'BatchEdit', 'batch-edit');
        app(SiteDeploymentService::class)->deployUpload(
            $project, $owner, $this->zipUpload([
                'index.html' => '<h1>Home</h1>',
                'a.txt' => 'a',
                'b.txt' => 'b',
            ]),
        );

        $this->actingAs($owner)
            ->post(route('files.batch-update', $project), [
                'base_version' => $project->fresh()->lock_version,
                'files' => [
                    ['path' => 'a.txt', 'content' => 'baru-a'],
                    ['path' => 'b.txt', 'content' => 'baru-b'],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $project->refresh();
        $this->assertSame(2, $project->deployments()->count());
        $directory = app(SiteDeploymentService::class)->directory($project, $project->workingDeployment);
        $this->assertSame('baru-a', File::get($directory.'/a.txt'));
        $this->assertSame('baru-b', File::get($directory.'/b.txt'));
    }

    public function test_binary_assets_can_be_added_without_entering_the_editor(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Aset', 'aset');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Home</h1>'));

        $binary = tempnam(sys_get_temp_dir(), 'luncur-bin-');
        file_put_contents($binary, "\x89PNG\r\n\x1a\n\x00binary");

        $this->actingAs($owner)
            ->post(route('files.assets', $project), [
                'base_version' => $project->fresh()->lock_version,
                'directory' => 'images',
                'assets' => [new UploadedFile($binary, 'logo.png', 'image/png', UPLOAD_ERR_OK, true)],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $project->refresh();
        $file = $project->workingDeployment->files->firstWhere('path', 'images/logo.png');

        $this->assertNotNull($file);
        $this->assertFalse($file->editable);
        $this->assertSame(
            "\x89PNG\r\n\x1a\n\x00binary",
            File::get(app(SiteDeploymentService::class)->directory($project, $project->workingDeployment).'/images/logo.png'),
        );
    }

    /**
     * Readiness separates blockers from advice and never claims to understand
     * runtime JavaScript.
     */
    public function test_readiness_reports_blockers_and_warnings(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Siap', 'siap');
        app(SiteDeploymentService::class)->deployUpload(
            $project, $owner, $this->zipUpload([
                'index.html' => '<link href="hilang.css" rel="stylesheet"><h1>Hai</h1>',
                'proses.php' => '<?php echo "halo";',
            ]),
        );

        $report = app(SiteReadinessService::class)->report($project->fresh()->workingDeployment);

        $this->assertFalse($report['ready']);
        $this->assertNotEmpty($report['blockers']);
        $this->assertStringContainsString('proses.php', implode(' ', $report['blockers']));
        $this->assertStringContainsString('hilang.css', implode(' ', $report['warnings']));
        $this->assertSame('index.html', $report['entry']);
    }

    public function test_readiness_is_clean_for_a_simple_static_site(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Bersih', 'bersih');
        app(SiteDeploymentService::class)->deployUpload(
            $project, $owner, $this->zipUpload([
                'index.html' => '<link href="assets/site.css" rel="stylesheet"><h1>Hai</h1>',
                'assets/site.css' => 'body{color:red}',
            ]),
        );

        $report = app(SiteReadinessService::class)->report($project->fresh()->workingDeployment);

        $this->assertTrue($report['ready']);
        $this->assertSame([], $report['blockers']);
        $this->assertSame([], $report['warnings']);
    }

    /**
     * A versioned asset URL is reachable for a published revision, but a
     * guessed deployment ID from an unpublished draft is not.
     */
    public function test_versioned_asset_urls_do_not_leak_unpublished_revisions(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = $this->makeProject($owner, 'Versi', 'versi');
        $published = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Publik</h1>'));
        $this->publish($project, $owner);
        $draft = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Draf rahasia</h1>'));

        $this->get('/v/'.$project->id.'/'.$published->id.'/index.html')->assertOk()->assertSee('Publik');
        $this->get('/v/'.$project->id.'/'.$draft->id.'/index.html')->assertNotFound();

        $this->actingAs($intruder)
            ->get('/v/'.$project->id.'/'.$draft->id.'/index.html')
            ->assertNotFound();

        // The owner may preview their own unpublished revision.
        $this->actingAs($owner)
            ->get('/v/'.$project->id.'/'.$draft->id.'/index.html')
            ->assertOk()
            ->assertSee('Draf rahasia');
    }

    public function test_a_trashed_project_stops_being_served(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Sampah', 'sampah');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Hidup</h1>'));
        $this->publish($project, $owner);
        $this->get('/s/sampah/')->assertOk();

        $this->actingAs($owner)->delete(route('projects.destroy', $project))->assertRedirect('/dashboard');

        $this->get('/s/sampah/')->assertNotFound();

        $this->actingAs($owner)->post(route('projects.restore', $project))->assertRedirect();
        $this->get('/s/sampah/')->assertOk()->assertSee('Hidup');
    }

    /**
     * Deletion is two-stage. The purge route binds trashed records so the trash
     * page can empty itself, which also makes a live project bindable: a single
     * request must not be able to destroy one that was never trashed.
     */
    public function test_a_live_project_cannot_be_purged_in_one_request(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hidup', 'hidup');
        $service = app(SiteDeploymentService::class);
        $deployment = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Hidup</h1>'));

        $this->actingAs($owner)
            ->delete(route('projects.purge', $project))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('projects', ['id' => $project->id, 'deleted_at' => null]);
        $this->assertFileExists($service->directory($project->fresh(), $deployment).'/index.html');

        // Once it is in the trash the purge still works.
        $this->actingAs($owner)->delete(route('projects.destroy', $project))->assertRedirect('/dashboard');

        $this->actingAs($owner)
            ->delete(route('projects.purge', $project))
            ->assertRedirect('/dashboard')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    }

    public function test_other_users_cannot_reach_operator_or_storage_of_another_account(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = $this->makeProject($owner, 'Pribadi', 'pribadi');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Pribadi</h1>'));

        $this->actingAs($intruder)->get(route('projects.show', $project))->assertForbidden();
        $this->actingAs($intruder)->post(route('shares.store', $project), ['deployment_id' => 'x'])->assertForbidden();
        $this->actingAs($intruder)->get(route('deployments.backup', [$project, $project->working_deployment_id]))->assertForbidden();
        $this->actingAs($intruder)->post(route('storage.projects.purge', $project))->assertForbidden();
    }

    /**
     * A pending hostname must not be able to hijack a request.
     *
     * The public route resolves a custom host before it looks at the slug, so a
     * domain that had not proven ownership used to serve whatever project
     * claimed it — for any slug in the URL. The DNS record the whole flow exists
     * to obtain was decorative.
     */
    public function test_an_unverified_domain_cannot_serve_content(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hijack', 'hijack');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Rahasia</h1>'));
        $this->publish($project, $owner);

        $this->get('/s/hijack/')->assertOk()->assertSee('Rahasia');

        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'belum-verifikasi.test');
        $this->assertSame('pending', $domain->status);

        // Another project's slug, reached with the pending host.
        $this->get('http://belum-verifikasi.test/s/proyek-lain/')
            ->assertNotFound();

        $this->assertNull(app(ProjectAccessService::class)->resolveHost('belum-verifikasi.test'));
    }

    /**
     * Publishing must not reset routing the client never mentioned.
     *
     * The dashboard sends only a note and a version. Defaulting an absent
     * `routing` to `static` took a SPA site off SPA routing on the next publish.
     */
    public function test_publishing_without_a_configuration_keeps_spa_routing(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Spa', 'spa');
        app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload(['index.html' => '<h1>Shell</h1>', 'app.js' => 'void 0;']),
        );
        $this->publish($project, $owner);

        app(ProjectReleaseService::class)->reconfigure(
            project: $project->refresh(),
            actor: $owner,
            configuration: ['routing' => 'spa', 'not_found' => null],
            expectedVersion: $project->lock_version,
        );

        $this->get('/s/spa/rute-dalam-spa')->assertOk()->assertSee('Shell');

        $this->actingAs($owner)
            ->post(route('deployments.publish', [$project, $project->refresh()->working_deployment_id]), [
                'base_version' => $project->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('spa', $project->refresh()->servingConfiguration()['routing']);
        $this->get('/s/spa/rute-dalam-spa')->assertOk()->assertSee('Shell');
    }

    /**
     * A configured 404 document must not disable SPA routing.
     *
     * Under SPA routing a document request is the application's own route, so it
     * outranks the 404 document. Checking the 404 document first meant adding one
     * silently broke every deep link.
     */
    public function test_a_not_found_document_does_not_disable_spa_deep_links(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Spa404', 'spa404');
        app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload([
                'index.html' => '<h1>Shell</h1>',
                '404.html' => '<h1>Tidak ada</h1>',
                'app.js' => 'void 0;',
            ]),
        );
        $this->publish($project, $owner);

        app(ProjectReleaseService::class)->reconfigure(
            project: $project->refresh(),
            actor: $owner,
            configuration: ['routing' => 'spa', 'not_found' => '404.html'],
            expectedVersion: $project->lock_version,
        );

        $this->get('/s/spa404/rute-dalam-spa')->assertOk()->assertSee('Shell');
        $this->get('/s/spa404/hilang.js')->assertNotFound()->assertSee('Tidak ada');
    }

    /**
     * The activity feed links to projects by the key the routes use.
     */
    public function test_the_activity_feed_links_projects_by_id(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Aktivitas', 'aktivitas');

        $this->actingAs($owner)
            ->get(route('activity.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('events.data.0.project.id', $project->id)
                ->where('events.data.0.project.slug', 'aktivitas'));

        $this->actingAs($owner)->get(route('projects.show', $project))->assertOk();
    }

    /**
     * The feed advertises a record of the actions that change a project, so a
     * revision produced by any path has to appear in it.
     *
     * Uploads, editor saves, file creation, asset uploads, renames, deletions
     * and restores all funnel through the same commit, which is the only place
     * that can cover them without a call site per endpoint.
     */
    public function test_every_revision_producing_path_records_an_activity_event(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Jejak', 'jejak');

        // Upload.
        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->htmlUpload('<h1>Satu</h1>'),
        );
        $this->assertDatabaseHas('activity_events', [
            'project_id' => $project->id,
            'action' => 'revision',
        ]);

        $file = $deployment->files->firstWhere('path', 'index.html');

        // Editor save.
        $this->actingAs($owner)->put(route('files.update', [$project, $file]), [
            'content' => '<h1>Dua</h1>',
            'base_version' => $project->fresh()->lock_version,
        ])->assertRedirect();

        // File creation.
        $this->actingAs($owner)->post(route('files.store', $project), [
            'path' => 'catatan.txt',
            'content' => 'catatan',
            'base_version' => $project->fresh()->lock_version,
        ])->assertRedirect();

        // Rename.
        $created = $project->fresh()->workingDeployment->files->firstWhere('path', 'catatan.txt');
        $this->actingAs($owner)->patch(route('files.rename', [$project, $created]), [
            'path' => 'catatan-baru.txt',
            'base_version' => $project->fresh()->lock_version,
        ])->assertRedirect();

        // Delete.
        $renamed = $project->fresh()->workingDeployment->files->firstWhere('path', 'catatan-baru.txt');
        $this->actingAs($owner)->delete(route('files.destroy', [$project, $renamed]), [
            'base_version' => $project->fresh()->lock_version,
        ])->assertRedirect();

        // A rejected write must not leave a trace.
        $revisions = DB::table('activity_events')
            ->where('project_id', $project->id)
            ->where('action', 'revision')
            ->count();
        $this->assertSame(5, $revisions);

        $this->actingAs($owner)->post(route('files.store', $project), [
            'path' => 'gagal.txt',
            'content' => 'x',
            'base_version' => 1,
        ])->assertSessionHasErrors('base_version');

        $this->assertSame(5, DB::table('activity_events')
            ->where('project_id', $project->id)
            ->where('action', 'revision')
            ->count());
    }

    /**
     * A project whose first upload was rejected never existed, so its creation
     * must not stay in the feed as a project-less event.
     */
    public function test_a_refused_creation_leaves_no_activity_event(): void
    {
        $owner = User::factory()->create();

        try {
            $this->actingAs($owner)->post(route('projects.store'), [
                'name' => 'Ditolak',
                'upload' => $this->zipUpload(['bukan-index.txt' => 'isi']),
            ]);
        } catch (ValidationException) {
            // The upload is refused; what matters is the event it must not leave.
        }

        $this->assertSame(0, DB::table('activity_events')->where('action', 'project_created')->count());
        $this->assertSame(0, $owner->projects()->withTrashed()->count());
    }

    /**
     * Renaming the display name is a project mutation, so it belongs in the feed
     * the way the slug change already was.
     */
    public function test_renaming_the_display_name_is_recorded(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Nama Lama', 'nama-lama');

        $this->actingAs($owner)->patch(route('projects.update', $project), [
            'name' => 'Nama Baru',
            'base_version' => $project->fresh()->lock_version,
        ])->assertRedirect();

        $event = DB::table('activity_events')
            ->where('project_id', $project->id)
            ->where('action', 'renamed')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(
            ['from' => 'Nama Lama', 'to' => 'Nama Baru'],
            json_decode((string) $event->details, true),
        );
    }

    /**
     * The account ceiling applies to every path that produces a revision.
     *
     * Only the upload path checked it, so an account at its limit could still
     * grow without bound through the editor, file creation, asset upload, and
     * restore.
     */
    public function test_the_quota_applies_to_editor_and_asset_revisions(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Batas', 'batas');
        $service = app(SiteDeploymentService::class);
        $deployment = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Isi</h1>'));
        $file = $deployment->files->firstWhere('path', 'index.html');

        // Just above what the account already holds, so any growth is refused.
        $used = app(StorageQuotaService::class)->used($owner->refresh());
        config(['luncur.account_storage_bytes' => $used]);

        $this->actingAs($owner)
            ->post(route('files.batch-update', $project), [
                'files' => [['path' => 'index.html', 'content' => '<h1>Isi yang jauh lebih panjang dari sebelumnya</h1>']],
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertSessionHasErrors('files');

        $this->actingAs($owner)
            ->post(route('files.store', $project), [
                'path' => 'catatan.txt',
                'content' => str_repeat('x', 2048),
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertSessionHasErrors('path');

        $this->actingAs($owner)
            ->post(route('files.assets', $project), [
                'directory' => '',
                'base_version' => $project->fresh()->lock_version,
                'assets' => [UploadedFile::fake()->image('besar.png', 400, 400)],
            ])
            ->assertSessionHasErrors('assets');

        $this->assertSame(
            $deployment->id,
            $project->fresh()->working_deployment_id,
            'A refused revision must not become the working copy.',
        );
    }

    /**
     * A retried job for an already-committed revision must not destroy it.
     *
     * Two attempts can overlap: the second finds the row still processing,
     * reruns the whole path, and — before this was fixed — failed to move its
     * staging directory onto the committed one and then deleted that directory
     * in its failure handler, leaving the project pointing at nothing.
     */
    public function test_a_repeated_commit_does_not_delete_the_committed_revision(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Ganda', 'ganda');
        $service = app(SiteDeploymentService::class);

        $deployment = $service->createProcessingDeployment(
            project: $project,
            actor: $owner,
            source: 'upload',
            originalName: 'site.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 4096,
        );

        $service->prepareReservedDeployment(
            $deployment,
            $this->zipUpload(['index.html' => '<h1>Satu</h1>']),
        );

        $directory = $service->directory($project, $deployment->refresh());
        $this->assertSame(Deployment::STATUS_READY, $deployment->status);
        $this->assertFileExists($directory.'/index.html');

        $deployment->forceFill([
            'status' => Deployment::STATUS_PROCESSING,
            'heartbeat_at' => now(),
        ])->save();

        try {
            $service->prepareReservedDeployment(
                $deployment->refresh(),
                $this->zipUpload(['index.html' => '<h1>Dua</h1>']),
            );
            $this->fail('A second commit of a ready revision must be refused.');
        } catch (ValidationException) {
            // expected
        }

        $this->assertFileExists($directory.'/index.html');
        $this->assertSame('<h1>Satu</h1>', File::get($directory.'/index.html'));
        $this->assertSame(1, $deployment->refresh()->files()->count());
    }

    /**
     * `base_version = 0` is a real version, not an absent one.
     */
    public function test_unpublish_accepts_the_initial_base_version(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Nol', 'nol');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Nol</h1>'));
        $this->publish($project, $owner);
        $this->assertTrue($project->refresh()->isPublished());

        $this->actingAs($owner)
            ->post(route('deployments.unpublish', $project), ['base_version' => 0])
            ->assertSessionHasErrors('base_version');

        $this->assertTrue($project->refresh()->isPublished());

        $this->actingAs($owner)
            ->post(route('deployments.unpublish', $project), ['base_version' => $project->lock_version])
            ->assertSessionHasNoErrors();

        $this->assertFalse($project->refresh()->isPublished());
    }

    /**
     * Taking a site offline must not also throw away how it was served: the
     * configuration that was in force becomes the project's own, so the next
     * publish — which the dashboard sends without a configuration block — keeps
     * the routing and 404 document instead of reverting to the default.
     */
    public function test_unpublish_keeps_the_serving_configuration(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Offline Spa', 'offline-spa');
        app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload([
                'index.html' => '<h1>Shell</h1>',
                '404.html' => '<h1>Tidak ada</h1>',
                'app.js' => 'void 0;',
            ]),
        );
        $this->publish($project, $owner);

        app(ProjectReleaseService::class)->reconfigure(
            project: $project->refresh(),
            actor: $owner,
            configuration: ['routing' => 'spa', 'not_found' => '404.html'],
            expectedVersion: $project->lock_version,
        );

        $this->get('/s/offline-spa/rute-dalam-spa')->assertOk()->assertSee('Shell');

        $this->actingAs($owner)
            ->post(route('deployments.unpublish', $project), ['base_version' => $project->refresh()->lock_version])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $project->refresh();
        $this->assertFalse($project->isPublished());
        $this->get('/s/offline-spa/rute-dalam-spa')->assertNotFound();

        $this->actingAs($owner)
            ->post(route('deployments.publish', [$project, $project->working_deployment_id]), [
                'base_version' => $project->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->get('/s/offline-spa/rute-dalam-spa')->assertOk()->assertSee('Shell');
        $this->get('/s/offline-spa/missing.js')->assertNotFound()->assertSee('Tidak ada');
    }
}
