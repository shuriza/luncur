<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Defence-in-depth headers on application responses, and the boundary that
 * keeps them off served content (which carries its own sandbox policy).
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-headers-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        config(['filesystems.disks.local.root' => $this->testStoragePath.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private']);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);
        parent::tearDown();
    }

    public function test_application_responses_carry_the_security_headers(): void
    {
        $response = $this->get('/')->assertOk();

        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        // The application must not accidentally run uploaded content inline.
        $this->assertStringNotContainsString('sandbox', $csp);
    }

    public function test_api_responses_carry_the_security_headers(): void
    {
        // Unauthenticated on purpose: even an error response is a response that
        // leaves the application and must not be missing the headers.
        $this->getJson('/api/projects/does-not-exist')
            ->assertUnauthorized()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_hsts_is_sent_only_over_https(): void
    {
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_served_content_keeps_its_sandbox_policy_and_is_not_framed_shut(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = $this->publishedProject($owner);

        $response = $this->get('/s/'.$project->slug.'/')->assertOk()->assertSee('Hello');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        // The content policy is left exactly as the serving layer wrote it.
        $this->assertStringContainsString('sandbox allow-scripts', $csp);

        // The application policy must not leak onto content: X-Frame-Options
        // would forbid the preview from embedding the very page it serves, and
        // the application CSP would replace the sandbox policy.
        $response->assertHeaderMissing('X-Frame-Options');
        $response->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_doctor_reports_the_header_configuration(): void
    {
        config(['app.url' => 'https://luncur.test']);
        Artisan::call('luncur:doctor');

        $this->assertStringContainsString('Header keamanan', Artisan::output());
    }

    private function publishedProject(User $owner): Project
    {
        $project = app(ProjectService::class)->create($owner, 'Header journey', 'header-journey');

        $archive = tempnam(sys_get_temp_dir(), 'luncur-headers-');
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', '<h1>Hello</h1>');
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

        return $project->refresh();
    }
}
