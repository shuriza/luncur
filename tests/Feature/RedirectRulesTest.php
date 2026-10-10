<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\CustomDomain;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAccessService;
use App\Services\ProjectBackupService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class RedirectRulesTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-redirects-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    /** @param array<string, string> $files */
    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-redirect-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    /**
     * @param  list<array{from: string, to: string, status: int}>  $redirects
     * @return array{User, Project, Deployment}
     */
    private function publishedProject(array $redirects, string $routing = 'static'): array
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Redirect rules', 'redirect-rules');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Application shell</h1>',
            'old.html' => '<h1>Old file</h1>',
            'destination.html' => '<h1>Destination page</h1>',
            '404.html' => '<h1>Custom missing page</h1>',
        ]));

        app(ProjectReleaseService::class)->publish(
            project: $project->refresh(),
            actor: $owner,
            deployment: $deployment,
            configuration: ['routing' => $routing, 'not_found' => '404.html', 'redirects' => $redirects],
            expectedVersion: $project->lock_version,
        );

        return [$owner, $project->refresh(), $deployment];
    }

    private function publishToken(User $owner, Project $project): string
    {
        return app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: $project,
            name: 'Redirect publisher',
            scopes: [ApiToken::SCOPE_PUBLISH],
            ttlDays: null,
        )['plaintext'];
    }

    private function assertRedirectValidationError(TestResponse $response): void
    {
        $response->assertUnprocessable()->assertJsonPath('errors', fn (array $errors): bool => array_any(
            array_keys($errors),
            fn (string $key): bool => $key === 'redirects' || $key === 'configuration.redirects' || str_starts_with($key, 'configuration.redirects.'),
        ));
    }

    public function test_a_served_redirect_is_marked_as_content_and_not_framed_shut(): void
    {
        [$owner, $project] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);

        // A redirect out of served content is still served content: it must
        // carry the marker and the sandbox policy, and must NOT pick up the
        // application's `X-Frame-Options`, or the preview frames it shut.
        $redirect = $this->get('/s/redirect-rules/old.html')->assertStatus(301);
        $redirect->assertHeader('X-Luncur-Content', '1');
        $redirect->assertHeaderMissing('X-Frame-Options');
        $this->assertStringContainsString(
            'sandbox',
            (string) $redirect->headers->get('Content-Security-Policy'),
        );

        // A served document is marked the same way, and stays frameable.
        $document = $this->get('/s/redirect-rules/index.html')->assertOk()->assertSee('Application shell');
        $document->assertHeader('X-Luncur-Content', '1');
        $document->assertHeaderMissing('X-Frame-Options');
    }

    public function test_redirects_match_exact_paths_before_files_spa_and_not_found_and_keep_the_raw_query(): void
    {
        [$owner, $project] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
            ['from' => '/legacy/', 'to' => '/destination.html', 'status' => 302],
            ['from' => '/missing.js', 'to' => '/destination.html', 'status' => 302],
        ], 'spa');
        $query = 'tag=a%2Fb&tag=c+d&empty=&flag&sig=%2f%2B';

        $this->get('/s/redirect-rules/old.html?'.$query)
            ->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html?'.$query)
            ->assertDontSee('Old file');
        $this->get('/s/redirect-rules/legacy')->assertStatus(302)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
        $this->get('/s/redirect-rules/legacy/')->assertStatus(302)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
        $this->get('/s/redirect-rules/missing.js')->assertStatus(302)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
        $this->get('/s/redirect-rules/legacy/child')->assertOk()->assertSee('Application shell');
        $this->get('/s/redirect-rules/Legacy')->assertOk()->assertSee('Application shell');
        $this->get('/s/redirect-rules/unmapped.js')->assertNotFound()->assertSee('Custom missing page');
        $this->get('/s/redirect-rules/destination.html')->assertOk()->assertSee('Destination page');

        $this->actingAs($owner)->post(route('projects.configuration', $project), [
            'routing' => 'static',
            'not_found' => '404.html',
            'base_version' => $project->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/s/redirect-rules/legacy')->assertStatus(302)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
        $this->get('/s/redirect-rules/legacy/child')->assertNotFound()->assertSee('Custom missing page');
    }

    public function test_root_is_a_valid_source_and_destination_without_escaping_the_site_namespace(): void
    {
        [$owner, $project] = $this->publishedProject([
            ['from' => '/', 'to' => '/destination.html', 'status' => 302],
        ]);

        $this->get('/s/redirect-rules/?campaign=home')->assertStatus(302)
            ->assertHeader('Location', '/s/redirect-rules/destination.html?campaign=home');

        $this->actingAs($owner)->post(route('projects.configuration', $project), [
            'routing' => 'static',
            'redirects' => [['from' => '/old.html', 'to' => '/', 'status' => 301]],
            'base_version' => $project->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/s/redirect-rules/old.html')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/');
        $this->get('/s/redirect-rules/')->assertOk()->assertSee('Application shell');
    }

    public function test_revision_share_and_preview_keep_their_namespace_and_pinned_redirect_rules(): void
    {
        [$owner, $project, $original] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);
        $share = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $original->id,
            label: null,
            ttlDays: null,
        );
        $capability = $this->actingAs($owner)->get(route('deployments.preview', [$project, $original]))->assertRedirect();
        $previewPrefix = rtrim(parse_url($capability->headers->get('Location'), PHP_URL_PATH), '/');
        $newer = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>New release</h1>',
        ]));
        $this->post(route('deployments.publish', [$project, $newer]), [
            'base_version' => $project->refresh()->lock_version,
            'configuration' => ['redirects' => [['from' => '/old.html', 'to' => '/', 'status' => 302]]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Capability and share access must work without the owner's session.
        Auth::forgetGuards();
        foreach (['/v/'.$project->id.'/'.$original->id, '/sh/'.$share['token'], $previewPrefix] as $prefix) {
            $this->get($prefix.'/old.html?x=%2F&x=two+words')->assertStatus(301)
                ->assertHeader('Location', $prefix.'/destination.html?x=%2F&x=two+words');
            $this->get($prefix.'/destination.html')->assertOk()->assertSee('Destination page');
        }
        $this->get('/s/redirect-rules/old.html')->assertStatus(302)
            ->assertHeader('Location', '/s/redirect-rules/');
    }

    public function test_verified_custom_host_redirects_keep_the_existing_public_route_namespace(): void
    {
        [$owner, $project] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'redirects.example.test');
        $domain->forceFill(['status' => CustomDomain::STATUS_VERIFIED, 'verified_at' => now()])->save();

        $this->get('https://redirects.example.test/old.html?raw=%2f')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html?raw=%2f');
    }

    /** @return iterable<string, array{array}> */
    public static function invalidRedirectRules(): iterable
    {
        foreach ([
            'external URL' => 'https://evil.example/landing',
            'protocol-relative URL' => '//evil.example/landing',
            'relative path' => 'landing',
            'parent segment' => '/safe/../landing',
            'current segment' => '/safe/./landing',
            'backslash' => '/safe\\landing',
            'encoded slash' => '/%2f%2fevil.example',
            'encoded traversal' => '/%2e%2e/landing',
            'query in rule' => '/landing?next=evil',
            'fragment in rule' => '/landing#part',
            'header injection' => "/landing\r\nX-Injected: yes",
        ] as $name => $target) {
            yield $name => [[['from' => '/old.html', 'to' => $target, 'status' => 301]]];
        }

        yield 'unsafe source' => [[['from' => '/%6fld.html', 'to' => '/destination.html', 'status' => 301]]];
        yield 'canonical duplicate sources' => [[
            ['from' => '/old', 'to' => '/destination.html', 'status' => 301],
            ['from' => '/old/', 'to' => '/', 'status' => 302],
        ]];
        yield 'self cycle after canonicalization' => [[['from' => '/old', 'to' => '/old/', 'status' => 301]]];
        yield 'indirect cycle' => [[
            ['from' => '/a', 'to' => '/b', 'status' => 301],
            ['from' => '/b', 'to' => '/c', 'status' => 302],
            ['from' => '/c', 'to' => '/a/', 'status' => 301],
        ]];
        yield 'unsupported status' => [[['from' => '/old.html', 'to' => '/', 'status' => 307]]];
        yield 'more than fifty rules' => [array_map(
            fn (int $index): array => ['from' => '/old-'.$index, 'to' => '/destination.html', 'status' => 301],
            range(1, 51),
        )];
    }

    #[DataProvider('invalidRedirectRules')]
    public function test_invalid_reconfiguration_leaves_the_live_release_and_version_unchanged(array $redirects): void
    {
        [$owner, $project] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);
        $releaseId = $project->published_release_id;
        $version = $project->lock_version;
        $releaseCount = $project->releases()->count();

        $this->assertRedirectValidationError($this->actingAs($owner)->postJson(route('projects.configuration', $project), [
            'routing' => 'static',
            'redirects' => $redirects,
            'base_version' => $version,
        ]));

        $this->assertSame($releaseId, $project->refresh()->published_release_id);
        $this->assertSame($version, $project->lock_version);
        $this->assertSame($releaseCount, $project->releases()->count());
        $this->get('/s/redirect-rules/old.html')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
    }

    public function test_web_and_api_publish_reject_unsafe_rules_without_replacing_the_live_release(): void
    {
        [$owner, $project, $deployment] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);
        $releaseId = $project->published_release_id;
        $version = $project->lock_version;
        $payload = [
            'base_version' => $version,
            'configuration' => ['redirects' => [['from' => '/old.html', 'to' => '//evil.example', 'status' => 302]]],
        ];

        $this->assertRedirectValidationError(
            $this->actingAs($owner)->postJson(route('deployments.publish', [$project, $deployment]), $payload),
        );
        $this->assertRedirectValidationError(
            $this->withToken($this->publishToken($owner, $project))->postJson('/api/projects/'.$project->id.'/publish', $payload),
        );

        $this->assertSame($releaseId, $project->refresh()->published_release_id);
        $this->assertSame($version, $project->lock_version);
        $this->get('/s/redirect-rules/old.html')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
    }

    public function test_fifty_acyclic_rules_are_accepted_and_a_chain_is_followed_one_hop_at_a_time(): void
    {
        $rules = array_map(
            fn (int $index): array => ['from' => '/step-'.$index, 'to' => '/step-'.($index + 1), 'status' => 301],
            range(1, 49),
        );
        $rules[] = ['from' => '/step-50', 'to' => '/destination.html', 'status' => 302];
        [$owner, $project, $deployment] = $this->publishedProject([]);

        $this->actingAs($owner)->post(route('deployments.publish', [$project, $deployment]), [
            'base_version' => $project->lock_version,
            'configuration' => ['redirects' => $rules],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/s/redirect-rules/step-1')->assertStatus(301)->assertHeader('Location', '/s/redirect-rules/step-2');
        $this->get('/s/redirect-rules/step-50')->assertStatus(302)->assertHeader('Location', '/s/redirect-rules/destination.html');
    }

    public function test_web_and_api_publish_inherit_omitted_redirects_but_an_explicit_empty_list_clears_them(): void
    {
        [$owner, $project] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);
        $newer = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>New workspace</h1>',
            'old.html' => '<h1>Replacement old file</h1>',
        ]));
        $this->actingAs($owner)->post(route('deployments.publish', [$project, $newer]), [
            'base_version' => $project->refresh()->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/s/redirect-rules/old.html')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
        $this->get('/s/redirect-rules/')->assertOk()->assertSee('New workspace');

        $token = $this->publishToken($owner, $project);
        $this->withToken($token)->postJson('/api/projects/'.$project->id.'/publish', [
            'base_version' => $project->refresh()->lock_version,
        ])->assertOk();
        $this->get('/s/redirect-rules/old.html')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');

        $this->withToken($token)->postJson('/api/projects/'.$project->id.'/publish', [
            'base_version' => $project->refresh()->lock_version,
            'configuration' => ['routing' => 'spa'],
        ])->assertOk();
        $this->get('/s/redirect-rules/old.html')->assertStatus(301);
        $this->get('/s/redirect-rules/deep-link')->assertOk()->assertSee('New workspace');

        $this->withToken($token)->postJson('/api/projects/'.$project->id.'/publish', [
            'base_version' => $project->refresh()->lock_version,
            'configuration' => ['redirects' => []],
        ])->assertOk();
        $this->get('/s/redirect-rules/old.html')->assertOk()->assertSee('Replacement old file');
    }

    public function test_reconfiguration_publishes_immediately_and_clearing_restores_the_existing_file(): void
    {
        [$owner, $project] = $this->publishedProject([]);
        $this->get('/s/redirect-rules/old.html')->assertOk()->assertSee('Old file');
        $this->actingAs($owner)->post(route('projects.configuration', $project), [
            'routing' => 'static',
            'redirects' => [['from' => '/old.html', 'to' => '/destination.html', 'status' => 302]],
            'base_version' => $project->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/s/redirect-rules/old.html')->assertStatus(302)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');

        $this->post(route('projects.configuration', $project), [
            'routing' => 'static',
            'redirects' => [],
            'base_version' => $project->refresh()->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/s/redirect-rules/old.html')->assertOk()->assertSee('Old file');
    }

    public function test_non_owners_and_stale_settings_cannot_replace_live_redirects(): void
    {
        [$owner, $project, $deployment] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);
        $intruder = User::factory()->create();
        $releaseId = $project->published_release_id;
        $version = $project->lock_version;
        $this->actingAs($intruder)->postJson(route('projects.configuration', $project), [
            'routing' => 'static', 'redirects' => [], 'base_version' => $version,
        ])->assertForbidden();
        $this->postJson(route('deployments.publish', [$project, $deployment]), [
            'configuration' => ['redirects' => []], 'base_version' => $version,
        ])->assertForbidden();
        $intruderToken = app(ProjectAccessService::class)->createToken(
            user: $intruder, project: null, name: 'Other owner', scopes: [ApiToken::SCOPE_PUBLISH], ttlDays: null,
        )['plaintext'];
        $this->withToken($intruderToken)->postJson('/api/projects/'.$project->id.'/publish', [
            'configuration' => ['redirects' => []], 'base_version' => $version,
        ])->assertForbidden();
        $this->actingAs($owner)->postJson(route('projects.configuration', $project), [
            'routing' => 'static', 'redirects' => [], 'base_version' => $version - 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('base_version');

        $this->assertSame($releaseId, $project->refresh()->published_release_id);
        $this->assertSame($version, $project->lock_version);
        $this->get('/s/redirect-rules/old.html')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html');
    }

    public function test_unpublish_then_publish_without_configuration_restores_redirects(): void
    {
        [$owner, $project, $deployment] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 301],
        ]);
        $this->actingAs($owner)->post(route('deployments.unpublish', $project), [
            'base_version' => $project->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/s/redirect-rules/old.html')->assertNotFound();

        $this->post(route('deployments.publish', [$project, $deployment]), [
            'base_version' => $project->refresh()->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/s/redirect-rules/old.html?return=yes')->assertStatus(301)
            ->assertHeader('Location', '/s/redirect-rules/destination.html?return=yes');
    }

    public function test_backup_import_restores_redirect_behavior_under_the_imported_projects_namespace(): void
    {
        [, $project, $deployment] = $this->publishedProject([
            ['from' => '/old.html', 'to' => '/destination.html', 'status' => 302],
        ]);
        $archive = app(ProjectBackupService::class)->export($project, $deployment);
        $importer = User::factory()->create();

        try {
            $imported = app(ProjectBackupService::class)->import(
                $importer,
                new UploadedFile($archive, 'backup.zip', 'application/zip', UPLOAD_ERR_OK, true),
            );
        } finally {
            File::delete($archive);
        }

        $this->actingAs($importer)->post(route('deployments.publish', [$imported, $imported->working_deployment_id]), [
            'base_version' => $imported->lock_version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $prefix = '/s/'.$imported->slug.'/';
        $this->get($prefix.'old.html?from=backup')->assertStatus(302)
            ->assertHeader('Location', $prefix.'destination.html?from=backup');
        $this->get($prefix.'destination.html')->assertOk()->assertSee('Destination page');
    }
}
