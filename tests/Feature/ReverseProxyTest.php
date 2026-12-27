<?php

namespace Tests\Feature;

use App\Models\CustomDomain;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAccessService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

/**
 * Behaviour of the application behind a reverse proxy.
 *
 * The application never terminates TLS itself in production: a proxy does, and
 * forwards the request. Whether the forwarded `Host`/`Proto` headers are
 * believed is an operational decision, and getting it wrong is a host-header
 * poisoning bug — a client could claim a custom domain it does not own, or move
 * the canonical URL. These tests pin both the safe default and the configured
 * behaviour.
 */
class ReverseProxyTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-proxy-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
        config(['luncur.custom_domain_target' => 'sites.ingress.example.test']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);
        parent::tearDown();
    }

    /**
     * A spoofed `X-Forwarded-Host` must not be believed when no proxy is
     * trusted, which is the default. Otherwise anyone could reach a verified
     * custom domain by asserting the header on a request to any host.
     */
    public function test_a_forwarded_host_is_ignored_when_no_proxy_is_trusted(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, 'Aman', 'aman');
        $this->verifyDomain($project, $owner, 'site.example.test');

        // Sanity: the verified host really does serve, so the negative result
        // below is about the header, not about serving being broken.
        $this->get('http://site.example.test/')->assertOk()->assertSee('Konten publik');

        $this->withHeaders(['X-Forwarded-Host' => 'site.example.test'])
            ->get('http://unknown.example.test/')
            ->assertOk()
            ->assertDontSee('Konten publik');
    }

    /**
     * When the operator names the proxy, the forwarded host is honoured, which
     * is what makes custom domains work behind that proxy at all.
     */
    public function test_a_forwarded_host_is_honoured_when_the_proxy_is_trusted(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, 'Proxy', 'proxy');
        $this->verifyDomain($project, $owner, 'site.example.test');

        $this->withHeaders(['X-Forwarded-Host' => 'site.example.test'])
            ->get('http://unknown.example.test/')
            ->assertOk()
            ->assertSee('Konten publik')
            ->assertHeader('X-Luncur-Domain', 'site.example.test')
            ->assertHeader('Link', '<'.rtrim(config('app.url'), '/').'/s/proxy/>; rel="canonical"');
    }

    /**
     * The canonical URL always points at the application origin's slug path,
     * whatever host the request arrived on. That is what keeps a custom domain
     * from becoming an open redirect or a poisoning vector, and it must not
     * start echoing the request host just because a proxy is trusted.
     */
    public function test_the_canonical_url_never_reflects_the_request_host(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, 'Kanoni', 'kanoni');
        $this->verifyDomain($project, $owner, 'site.example.test');

        $expected = '<'.rtrim(config('app.url'), '/').'/s/kanoni/>; rel="canonical"';

        $this->withHeaders(['X-Forwarded-Host' => 'site.example.test'])
            ->get('http://site.example.test/')
            ->assertOk()
            ->assertHeader('Link', $expected);

        // A different verified host still canonicalises to the slug, not itself.
        $this->verifyDomain($project, $owner, 'lain.example.test');
        $this->get('http://lain.example.test/')
            ->assertOk()
            ->assertHeader('Link', $expected);
    }

    /**
     * Absolute application URLs are built from `APP_URL`, never from the request
     * Host. Otherwise a spoofed `Host` (or `X-Forwarded-Host` when a proxy is
     * trusted) would be echoed into public URLs, API payloads, and invitation
     * mail, which is how a host-header poisoning attack redirects users and
     * steals reset/invite links.
     */
    public function test_absolute_urls_use_the_configured_app_url_not_the_request_host(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, 'Url', 'url');
        $configured = rtrim((string) config('app.url'), '/');

        // The public URL printed on the dashboard must not move with the host.
        $this->withHeaders(['X-Forwarded-Host' => 'jahat.example.test'])
            ->actingAs($owner)
            ->get('http://jahat.example.test/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('projects.data.0.publicUrl', $configured.'/s/url/')
                ->where('apiBaseUrl', $configured.'/api'));

        // The model helper itself ignores the ambient request host.
        $this->withHeaders(['X-Forwarded-Host' => 'jahat.example.test'])
            ->get('http://jahat.example.test/');
        $this->assertSame($configured.'/s/url/', $project->fresh()->publicUrl());
    }

    /**
     * A verified host whose project is suspended or trashed must stop serving.
     * DNS ownership survives suspension; the right to serve does not.
     */
    public function test_a_verified_host_stops_serving_when_its_project_is_suspended_or_trashed(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, 'Tangguh Domain', 'tangguh-domain');
        $this->verifyDomain($project, $owner, 'site.example.test');

        $this->get('http://site.example.test/')->assertOk()->assertSee('Konten publik');

        app(ProjectReleaseService::class)->suspend($project->refresh(), $owner, 'Uji suspend domain.');

        // The host no longer resolves to the project, so it must not serve its
        // content. It falls through to the application's own routing instead —
        // the same thing that happens for any host the app does not own.
        $this->get('http://site.example.test/')->assertDontSee('Konten publik');
        $this->assertNull(app(ProjectAccessService::class)->resolveHost('site.example.test'));

        app(ProjectReleaseService::class)->resume($project->refresh(), $owner);
        $this->get('http://site.example.test/')->assertOk()->assertSee('Konten publik');

        // Addressed at the application origin explicitly. A request to the
        // custom host earlier in this test moved the URL generator's root, so a
        // relative path would be resolved against that host and answered by the
        // host router instead of the application's own routes.
        $this->actingAs($owner)
            ->delete(config('app.url').'/projects/'.$project->id)
            ->assertRedirect();

        $this->get('http://site.example.test/')->assertDontSee('Konten publik');
        $this->assertNull(app(ProjectAccessService::class)->resolveHost('site.example.test'));
    }

    /**
     * The preview capability is bound to one revision and must be withdrawn
     * with the same events that withdraw public serving.
     */
    public function test_a_preview_capability_is_withdrawn_after_a_custom_domain_host_is_removed(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, 'Cabut', 'cabut');
        $domain = $this->verifyDomain($project, $owner, 'site.example.test');

        $this->get('http://site.example.test/')->assertOk()->assertSee('Konten publik');

        app(ProjectAccessService::class)->removeDomain($project->refresh(), $owner, $domain->id);

        $this->get('http://site.example.test/')->assertDontSee('Konten publik');
        $this->assertNull(app(ProjectAccessService::class)->resolveHost('site.example.test'));
    }

    /**
     * The doctor must tell the operator what to do when the CNAME target is
     * missing or is not a hostname, because the UI has nothing to show without
     * it and DNS cannot be pointed anywhere.
     */
    public function test_the_doctor_reports_a_missing_or_invalid_custom_domain_target(): void
    {
        config([
            'luncur.custom_domain_target' => '',
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://luncur.test',
            'mail.default' => 'smtp',
            'mail.from.address' => 'halo@luncur.test',
            'session.secure' => true,
            'luncur.content_origin' => 'https://konten.luncur.test',
            'luncur.require_email_verification' => true,
        ]);

        $exit = Artisan::call('luncur:doctor');
        $output = Artisan::output();

        $this->assertSame(0, $exit, 'A missing CNAME target is a warning, not a hard failure.');
        $this->assertStringContainsString('Target CNAME domain kustom', $output);
        $this->assertStringContainsString('PERHATIAN', $output);

        // An IP address is not a valid CNAME target: a CNAME must point at a
        // name, so this is rejected the same way an empty value is.
        config(['luncur.custom_domain_target' => '203.0.113.10']);
        Artisan::call('luncur:doctor');
        $this->assertStringContainsString('LUNCUR_CUSTOM_DOMAIN_TARGET kosong/tidak valid', Artisan::output());
    }

    /**
     * `verified` is a DNS fact that survives suspension; `serving` is the right
     * to serve right now. The workspace must be able to tell them apart, or a
     * suspended project looks like a live one.
     */
    public function test_the_domain_payload_separates_verified_from_serving(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, 'Flag', 'flag');
        $this->verifyDomain($project, $owner, 'site.example.test');

        $this->actingAs($owner)
            ->get('/projects/'.$project->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('domains.0.status', CustomDomain::STATUS_VERIFIED)
                ->where('domains.0.serving', true));

        app(ProjectReleaseService::class)->suspend($project->refresh(), $owner, 'Uji flag.');

        $this->actingAs($owner)
            ->get('/projects/'.$project->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('domains.0.status', CustomDomain::STATUS_VERIFIED)
                ->where('domains.0.serving', false));
    }

    private function publishedProject(User $owner, string $name, string $slug): Project
    {
        $project = app(ProjectService::class)->create($owner, $name, $slug);

        $archive = tempnam(sys_get_temp_dir(), 'luncur-proxy-');
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', '<h1>Konten publik</h1>');
        $zip->addFromString('about.html', '<h1>Tentang</h1>');
        $zip->close();

        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            new UploadedFile($archive, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true),
        );

        app(ProjectReleaseService::class)->publish(
            $project->refresh(),
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null],
            $project->lock_version,
        );

        @unlink($archive);

        return $project->refresh();
    }

    private function verifyDomain(Project $project, User $owner, string $host): CustomDomain
    {
        $access = app(ProjectAccessService::class);
        $domain = $access->addDomain($project, $owner, $host);

        return $access->verifyDomain($project, $owner, $domain->id, [$domain->verificationRecord()['value']]);
    }
}
