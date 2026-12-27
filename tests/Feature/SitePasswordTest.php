<?php

namespace Tests\Feature;

use App\Models\ActivityEvent;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Services\ProjectAccessService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\SitePasswordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;
use ZipArchive;

class SitePasswordTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-site-password-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    public function test_a_published_site_without_a_password_stays_public(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);

        $this->get('/s/gerbang/')
            ->assertOk()
            ->assertSee('RahasiaGerak')
            ->assertHeaderMissing('X-Robots-Tag');

        $this->assertDatabaseHas('project_traffic_days', [
            'project_id' => $project->id,
            'path' => '/',
            'views' => 1,
        ]);
    }

    public function test_a_password_hides_the_published_site_until_the_visitor_unlocks_it(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $password = 'kunci-situs-1';
        $this->grant($owner, $project, $password);

        $locked = $this->get('/s/gerbang/');
        $locked->assertUnauthorized()
            ->assertSee('Situs ini terkunci')
            ->assertDontSee('RahasiaGerak')
            ->assertHeader('X-Robots-Tag', 'noindex');
        $this->assertSame(0, DB::table('project_traffic_days')->where('project_id', $project->id)->count());

        $wrong = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'bukan-ini'));
        $wrong->assertUnauthorized()->assertSee('Kata sandi salah.')->assertDontSee('RahasiaGerak');
        $this->assertNull($this->gateCookie($wrong));

        $opened = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), $password));
        $opened->assertStatus(303);
        $this->assertSame(rtrim((string) config('app.url'), '/').'/s/gerbang/', $opened->headers->get('Location'));

        $cookie = $this->gateCookie($opened);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('luncur_site_access', $cookie->getName());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertNull($cookie->getDomain());

        $this->withUnlock($opened)
            ->get('/s/gerbang/')
            ->assertOk()
            ->assertSee('RahasiaGerak');
        $this->assertDatabaseHas('project_traffic_days', [
            'project_id' => $project->id,
            'path' => '/',
            'views' => 1,
        ]);
        $this->withUnlock($opened)
            ->get('/s/gerbang/style.css')
            ->assertOk()
            ->assertSee('color:blue', false);
    }

    public function test_versioned_assets_stay_hidden_until_the_same_unlock(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $deployment = $project->publishedRelease->deployment;

        $this->get('/v/'.$project->id.'/'.$deployment->id.'/')
            ->assertNotFound()
            ->assertDontSee('RahasiaGerak');

        $locked = $this->get('/s/gerbang/');
        $opened = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'kunci-situs-1'));
        $this->withUnlock($opened)
            ->get('/v/'.$project->id.'/'.$deployment->id.'/')
            ->assertOk()
            ->assertSee('RahasiaGerak')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_replacing_the_password_invalidates_an_existing_unlock(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $locked = $this->get('/s/gerbang/');
        $opened = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'kunci-situs-1'));
        $this->actingAs($owner)->post(route('projects.site-password.update', $project), [
            'password' => 'kunci-situs-2',
            'password_confirmation' => 'kunci-situs-2',
        ])->assertRedirect();

        $this->withUnlock($opened)
            ->get('/s/gerbang/')
            ->assertUnauthorized()
            ->assertDontSee('RahasiaGerak');
    }

    public function test_an_unlock_is_only_valid_on_its_original_host_for_fourteen_days(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $locked = $this->get('/s/gerbang/');
        $opened = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'kunci-situs-1'));
        $this->withUnlock($opened);

        $this->get('https://konten.luncur.test/s/gerbang/')->assertUnauthorized();
        $this->travel(13)->days();
        $this->get('/s/gerbang/')->assertSee('RahasiaGerak');
        $this->travel(1)->day();
        $this->get('/s/gerbang/')->assertUnauthorized()->assertDontSee('RahasiaGerak');
    }

    public function test_an_expired_form_does_not_grant_access_even_with_the_right_password(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $locked = $this->get('/s/gerbang/');
        $this->travel(31)->minutes();

        $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'kunci-situs-1'))
            ->assertUnauthorized()
            ->assertSee('Formulir kedaluwarsa')
            ->assertCookieMissing('luncur_site_access');
    }

    public function test_clearing_the_password_makes_the_site_public_again(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');

        $this->actingAs($owner)
            ->delete(route('projects.site-password.destroy', $project))
            ->assertRedirect();

        $this->get('/s/gerbang/')->assertOk()->assertSee('RahasiaGerak');
        $this->assertNull($project->fresh()->site_password);
    }

    public function test_share_links_and_the_workspace_preview_do_not_ask_for_the_site_password(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $share = app(ProjectAccessService::class)->share(
            $project,
            $owner,
            $project->publishedRelease->deployment_id,
            'klien',
            null,
        );

        $this->get('/sh/'.$share['token'].'/')->assertOk()->assertSee('RahasiaGerak');

        $preview = $this->actingAs($owner)->get(route('projects.preview', $project))->assertRedirect();
        $previewPath = parse_url((string) $preview->headers->get('Location'), PHP_URL_PATH);
        $this->get($previewPath)->assertOk()->assertSee('RahasiaGerak');
    }

    public function test_an_unpublished_or_suspended_site_stays_not_found_instead_of_showing_the_gate(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');

        app(ProjectReleaseService::class)->unpublish($project->fresh(), $owner, $project->fresh()->lock_version);

        $this->get('/s/gerbang/')->assertNotFound()->assertDontSee('Situs ini terkunci');

        $republished = $this->publishedProject($owner, 'gerbang-lagi', 'Lagi');
        $this->grant($owner, $republished, 'kunci-situs-1');
        $republished->forceFill(['suspended_at' => now()])->save();

        $this->get('/s/gerbang-lagi/')->assertNotFound();
    }

    public function test_a_custom_domain_uses_the_same_gate_and_keeps_the_unlock_on_that_host(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'www.gerbang.example.test');
        app(ProjectAccessService::class)->verifyDomain(
            $project,
            $owner,
            $domain->id,
            [$domain->verificationRecord()['value']],
        );

        $locked = $this->get('http://www.gerbang.example.test/about.html');
        $locked->assertUnauthorized()->assertDontSee('Tentang');

        $opened = $this->post(
            'http://www.gerbang.example.test/__luncur/unlock',
            $this->unlockPayload($locked->getContent(), 'kunci-situs-1', '/about.html'),
        );
        $opened->assertStatus(303);
        $this->assertSame('http://www.gerbang.example.test/about.html', $opened->headers->get('Location'));

        $this->withUnlock($opened)
            ->get('http://www.gerbang.example.test/about.html')
            ->assertOk()
            ->assertSee('Tentang');
    }

    public function test_assets_on_another_origin_carry_a_token_and_reject_a_bare_versioned_url(): void
    {
        $this->freezeTime();
        config(['luncur.content_origin' => 'https://konten.luncur.test']);
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'www.gerbang.example.test');
        app(ProjectAccessService::class)->verifyDomain(
            $project,
            $owner,
            $domain->id,
            [$domain->verificationRecord()['value']],
        );

        $locked = $this->get('http://www.gerbang.example.test/');
        $opened = $this->post(
            'http://www.gerbang.example.test/__luncur/unlock',
            $this->unlockPayload($locked->getContent(), 'kunci-situs-1'),
        );
        $page = $this->withUnlock($opened)
            ->get('http://www.gerbang.example.test/')
            ->assertOk();

        $deployment = $project->fresh()->publishedRelease->deployment;
        $prefix = 'https://konten.luncur.test/v/'.$project->id.'/'.$deployment->id.'/';
        $this->assertSame(1, preg_match('#<link rel="stylesheet" href="([^"]+)"#', $page->getContent(), $matches));
        $stylesheet = $matches[1];
        $this->assertStringStartsWith($prefix, $stylesheet);
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
        $this->get($stylesheet)->assertOk()->assertSee('color:blue', false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get($prefix.'style.css')->assertNotFound();

        $this->travel(6)->hours();
        $this->get($stylesheet)->assertNotFound();
    }

    public function test_the_return_path_cannot_leave_the_site(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $locked = $this->get('/s/gerbang/');

        $opened = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload(
            $locked->getContent(),
            'kunci-situs-1',
            'https://evil.test/phish',
        ));

        $this->assertSame(rtrim((string) config('app.url'), '/').'/s/gerbang/', $opened->headers->get('Location'));
    }

    public function test_asset_links_are_bound_to_one_published_revision_and_revoked_on_password_change(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');
        $first = $project->publishedRelease->deployment_id;
        $locked = $this->get('/s/gerbang/');
        $opened = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'kunci-situs-1'));
        $page = $this->withUnlock($opened)->get('/s/gerbang/');
        $this->assertSame(1, preg_match('#<base href="([^"]+)"#', $page->getContent(), $matches));
        $asset = $matches[1].'style.css';
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];

        $next = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Revisi kedua</h1>',
            'style.css' => 'body{color:red}',
        ]));
        app(ProjectReleaseService::class)->publish(
            project: $project->refresh(),
            actor: $owner,
            deployment: $next,
            configuration: ['routing' => 'static', 'not_found' => null],
            expectedVersion: $project->lock_version,
        );

        $this->get($asset)->assertSee('color:blue', false);
        $this->get(str_replace($first, $next->id, $asset))->assertNotFound();
        $this->grant($owner, $project->refresh(), 'kunci-situs-2');
        $this->get($asset)->assertNotFound();
    }

    public function test_repeated_wrong_passwords_are_rate_limited_without_serving_the_site(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');

        $status = 401;
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $locked = $this->get('/s/gerbang/');
            $status = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'salah-'.$attempt))->status();
        }

        $this->assertSame(401, $status);
        $locked = $this->get('/s/gerbang/');
        $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), 'salah-lagi'))
            ->assertStatus(429)
            ->assertSee('Terlalu banyak percobaan')
            ->assertDontSee('RahasiaGerak');
    }

    public function test_a_viewer_cannot_set_or_clear_the_password_and_the_secret_is_not_exposed(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $password = 'kunci-situs-1';
        $viewer = User::factory()->create(['email_verified_at' => now()]);
        $project->members()->create(['user_id' => $viewer->id, 'role' => ProjectMember::ROLE_VIEWER]);

        $this->actingAs($viewer)->post(route('projects.site-password.update', $project), [
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertForbidden();

        $this->grant($owner, $project, $password);
        $this->actingAs($viewer)
            ->delete(route('projects.site-password.destroy', $project))
            ->assertForbidden();
        $this->assertNotNull($project->fresh()->site_password);

        $page = $this->actingAs($owner)->get(route('projects.show', $project));
        $page->assertOk()->assertInertia(fn (Assert $inertia) => $inertia
            ->where('project.hasSitePassword', true)
            ->missing('project.sitePassword')
            ->missing('project.site_password'));
        $this->assertStringNotContainsString($password, $page->getContent());
        $this->assertStringNotContainsString((string) $project->fresh()->site_password, $page->getContent());

        $event = ActivityEvent::query()->where('action', 'site_password_enabled')->first();
        $this->assertNotNull($event);
        $this->assertSame([], $event->details);
        $this->assertStringNotContainsString($password, json_encode($event->details));
    }

    public function test_a_short_or_unconfirmed_password_is_rejected(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);

        $this->actingAs($owner)->from(route('projects.show', $project))->post(route('projects.site-password.update', $project), [
            'password' => 'pendek',
            'password_confirmation' => 'pendek',
        ])->assertRedirect(route('projects.show', $project))->assertSessionHasErrors('password');

        $this->actingAs($owner)->post(route('projects.site-password.update', $project), [
            'password' => 'kunci-situs-1',
            'password_confirmation' => 'kunci-lain',
        ])->assertSessionHasErrors('password');

        $this->assertNull($project->fresh()->site_password);
    }

    public function test_passwords_must_fit_the_same_byte_limit_when_saving_and_unlocking(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $password = str_repeat('é', 36);
        $endpoint = route('projects.site-password.update', $project);

        $this->actingAs($owner)->post($endpoint, [
            'password' => $password.'a',
            'password_confirmation' => $password.'a',
        ])->assertSessionHasErrors(['password' => 'Kata sandi situs maksimal 72 byte.']);
        $this->assertNull($project->fresh()->site_password);

        $this->post($endpoint, [
            'password' => "kunci\0situs",
            'password_confirmation' => "kunci\0situs",
        ])->assertSessionHasErrors(['password' => 'Kata sandi situs mengandung karakter yang tidak didukung.']);
        $this->assertNull($project->fresh()->site_password);

        $this->post($endpoint, [
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasNoErrors();
        $locked = $this->get('/s/gerbang/');
        $opened = $this->post('/s/gerbang/__luncur/unlock', $this->unlockPayload($locked->getContent(), $password));
        $this->withUnlock($opened)->get('/s/gerbang/')->assertSee('RahasiaGerak');
    }

    public function test_duplicating_a_project_does_not_copy_the_site_password(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $this->grant($owner, $project, 'kunci-situs-1');

        $copy = app(ProjectService::class)->duplicate($project->fresh(), $owner, 'Salinan gerbang');

        $this->assertNull($copy->site_password);
    }

    private function grant(User $owner, Project $project, string $password): void
    {
        app(SitePasswordService::class)->grant($project, $owner, $password);
        $project->refresh();
    }

    /**
     * @return array{ticket: string, password: string, next: string, _token: string}
     */
    private function unlockPayload(string $html, string $password, string $next = '/'): array
    {
        $this->assertMatchesRegularExpression('/name="ticket" value="([^"]+)"/', $html);
        preg_match('/name="ticket" value="([^"]+)"/', $html, $matches);

        return [
            'ticket' => html_entity_decode($matches[1], ENT_QUOTES),
            'password' => $password,
            'next' => $next,
            '_token' => csrf_token(),
        ];
    }

    private function gateCookie(TestResponse $response): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'luncur_site_access') {
                return $cookie;
            }
        }

        return null;
    }

    private function withUnlock(TestResponse $response): static
    {
        $cookie = $this->gateCookie($response);
        $this->assertInstanceOf(Cookie::class, $cookie);

        return $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    private function publishedProject(User $owner, string $slug = 'gerbang', string $name = 'Gerbang'): Project
    {
        $project = app(ProjectService::class)->create($owner, $name, $slug);
        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload([
                'index.html' => '<h1>RahasiaGerak</h1><link rel="stylesheet" href="/style.css">',
                'about.html' => '<h1>Tentang</h1>',
                'style.css' => 'body{color:blue}',
            ]),
        );
        app(ProjectReleaseService::class)->publish(
            project: $project->refresh(),
            actor: $owner,
            deployment: $deployment,
            configuration: ['routing' => 'static', 'not_found' => null, 'redirects' => []],
            expectedVersion: $project->lock_version,
        );

        return $project->refresh();
    }

    /** @param array<string, string> $files */
    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-gate-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }
}
