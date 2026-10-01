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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class CustomDomainServingTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-domain-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
        Notification::fake();
        config(['luncur.custom_domain_target' => 'sites.ingress.example.test']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);
        parent::tearDown();
    }

    private function project(User $owner): Project
    {
        $project = app(ProjectService::class)->create($owner, 'Domain journey', 'domain-journey');
        $archive = tempnam(sys_get_temp_dir(), 'luncur-domain-');
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', '<h1>Root canonical</h1>');
        $zip->addFromString('about.html', '<h1>About page</h1>');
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

    public function test_verified_host_serves_root_and_pages_with_canonical_slug_and_privacy_safe_stats(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = $this->project($owner);
        $domains = app(ProjectAccessService::class);
        $domain = $domains->addDomain($project, $owner, 'WWW.Example.test');
        $this->assertSame('www.example.test', $domain->host);
        $this->assertNull($domains->resolveHost($domain->host));
        $this->get('http://www.example.test/about.html')->assertNotFound();

        $domains->verifyDomain($project, $owner, $domain->id, [$domain->verificationRecord()['value']]);
        $this->assertSame('https://www.example.test/', $project->fresh()->customPublicUrl());
        $this->assertSame('sites.ingress.example.test', $domain->customVerificationRecord()['value']);

        $this->get('http://www.example.test/')->assertOk()->assertSee('Root canonical')
            ->assertHeader('Link', '<'.rtrim(config('app.url'), '/').'/s/domain-journey/>; rel="canonical"')
            ->assertHeader('X-Luncur-Domain', 'www.example.test');
        $this->get('http://www.example.test/about.html?campaign=ignored')->assertOk()->assertSee('About page');
        $this->get('http://www.example.test/missing.html')->assertNotFound();
        $this->get('http://wrong.example.test/about.html')->assertNotFound();

        $this->assertDatabaseHas('project_traffic_days', ['project_id' => $project->id, 'path' => '/', 'views' => 1]);
        $this->assertDatabaseHas('project_traffic_days', ['project_id' => $project->id, 'path' => '/about.html', 'views' => 1]);
        $this->assertSame(2, DB::table('project_traffic_days')->where('project_id', $project->id)->sum('views'));

        $this->actingAs($owner)->get(route('projects.show', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('domains.0.status', CustomDomain::STATUS_VERIFIED)
                ->where('domains.0.originUrl', 'https://www.example.test/')
                ->where('domains.0.cnameTarget', 'sites.ingress.example.test')
                ->where('domains.0.verificationRecord.value', null));
    }

    public function test_dns_ownership_does_not_claim_tls_is_operational(): void
    {
        $owner = User::factory()->create();
        $project = $this->project($owner);
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'secure.example.test');
        $this->assertStringStartsWith('https://secure.example.test/', $domain->originUrl());
        $this->assertSame('pending', $domain->status);
        $this->assertSame('sites.ingress.example.test', $domain->customVerificationRecord()['value']);
    }
}
