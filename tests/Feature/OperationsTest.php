<?php

namespace Tests\Feature;

use App\Jobs\ProcessDeploymentJob;
use App\Models\ApiToken;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\DnsTxtResolver;
use App\Services\ProjectAccessService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\StorageMaintenanceService;
use App\Services\StorageQuotaService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use ZipArchive;

/**
 * Background upkeep and revision state.
 *
 * A revision is reserved before its files exist, so every path that consumes a
 * revision has to respect that state: publishing, restoring, and quota
 * accounting all behave differently for work that never finished.
 */
class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-ops-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    private function htmlUpload(string $contents, string $name = 'index.html'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-ops-html-');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, 'text/html', UPLOAD_ERR_OK, true);
    }

    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-ops-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    private function makeProject(User $owner, string $name, string $slug): Project
    {
        return app(ProjectService::class)->create($owner, $name, $slug);
    }

    public function test_a_rejected_upload_leaves_a_revision_that_explains_itself(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Gagal', 'gagal');

        // A ZIP without an index document is rejected during preparation.
        $this->actingAs($owner)
            ->post(route('deployments.store', $project), [
                'upload' => $this->zipUpload(['catatan.txt' => 'tanpa index']),
            ])
            ->assertSessionHasErrors('upload');

        $failed = $project->deployments()->latest('id')->first();

        $this->assertInstanceOf(Deployment::class, $failed);
        $this->assertTrue($failed->isFailed());
        $this->assertNotNull($failed->failure_reason);
        $this->assertStringContainsString('index.html', (string) $failed->failure_reason);

        // The reservation is released, so the failed attempt costs no quota.
        $this->assertSame(0, $failed->reserved_size);
        $this->assertSame(0, app(StorageQuotaService::class)->reserved($owner));

        // The working pointer is untouched: a failure never replaces good work.
        $this->assertNull($project->fresh()->working_deployment_id);
    }

    public function test_a_revision_that_is_still_processing_cannot_be_published_or_restored(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Antre', 'antre');
        $service = app(SiteDeploymentService::class);

        $ready = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Lama</h1>'));

        $pending = $service->createProcessingDeployment(
            project: $project,
            actor: $owner,
            source: 'upload',
            originalName: 'site.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 1024,
        );

        $this->assertTrue($pending->isProcessing());

        $this->actingAs($owner)
            ->post(route('deployments.publish', [$project, $pending]), [
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertSessionHasErrors('deployment_id');

        $this->assertNull($project->fresh()->published_release_id);

        $this->actingAs($owner)
            ->post(route('deployments.restore', [$project, $pending]), [
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertNotFound();

        $this->assertSame($ready->id, $project->fresh()->working_deployment_id);
    }

    public function test_a_queued_upload_reserves_space_and_finishes_through_the_job(): void
    {
        config(['luncur.queue_deployments' => true]);
        // The sync driver would run the job inside the request, which is the
        // other supported mode. This test covers the queued one.
        config(['queue.default' => 'database']);
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Antrean', 'antrean');

        $this->actingAs($owner)
            ->post(route('deployments.store', $project), [
                'upload' => $this->zipUpload(['index.html' => '<h1>Antre</h1>']),
            ])
            ->assertSessionHasNoErrors();

        $reserved = $project->deployments()->latest('id')->firstOrFail();
        $this->assertTrue($reserved->isProcessing());
        $this->assertGreaterThan(0, $reserved->reserved_size);
        $this->assertSame($reserved->reserved_size, app(StorageQuotaService::class)->reserved($owner));
        $this->assertDatabaseCount('jobs', 1);

        $job = null;
        foreach (Storage::disk('local')->files('deployments/incoming') as $path) {
            $job = new ProcessDeploymentJob(
                deploymentId: $reserved->id,
                actorId: $owner->id,
                storedPath: $path,
                originalName: 'site.zip',
            );
            break;
        }

        $this->assertInstanceOf(ProcessDeploymentJob::class, $job, 'Upload was not parked for the worker.');

        $job->handle(app(SiteDeploymentService::class));

        $finished = $reserved->fresh();
        $this->assertTrue($finished->isReady());
        $this->assertSame(1, $finished->file_count);
        $this->assertSame(0, $finished->reserved_size);
        $this->assertSame($finished->id, $project->fresh()->working_deployment_id);
        $this->assertSame([], Storage::disk('local')->files('deployments/incoming'));

        // Running the same job twice must not produce a second revision.
        $job->handle(app(SiteDeploymentService::class));
        $this->assertSame(1, $project->deployments()->count());
    }

    public function test_the_reaper_fails_abandoned_work_and_returns_its_space(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Mati', 'mati');
        $service = app(SiteDeploymentService::class);

        $stale = $service->createProcessingDeployment(
            project: $project,
            actor: $owner,
            source: 'upload',
            originalName: 'site.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 2048,
        );

        $this->assertSame(2048, app(StorageQuotaService::class)->reserved($owner));

        // A worker that never reported in is stale immediately.
        $stale->forceFill([
            'heartbeat_at' => now()->subSeconds(ProcessDeploymentJob::STALE_AFTER_SECONDS + 60),
        ])->save();

        $this->artisan('luncur:reap-deployments')->assertSuccessful();

        $this->assertTrue($stale->fresh()->isFailed());
        $this->assertSame(0, $stale->fresh()->reserved_size);
        $this->assertSame(0, app(StorageQuotaService::class)->reserved($owner));
    }

    public function test_the_reaper_leaves_a_working_job_alone(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hidup', 'hidup');

        $active = app(SiteDeploymentService::class)->createProcessingDeployment(
            project: $project,
            actor: $owner,
            source: 'upload',
            originalName: 'site.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 512,
        );

        $this->artisan('luncur:reap-deployments')->assertSuccessful();

        $this->assertTrue($active->fresh()->isProcessing());
    }

    public function test_purging_the_trash_removes_only_expired_projects(): void
    {
        $owner = User::factory()->create();
        $service = app(SiteDeploymentService::class);

        $expired = $this->makeProject($owner, 'Kedaluwarsa', 'kedaluwarsa');
        $service->deployUpload($expired, $owner, $this->htmlUpload('<h1>Lama</h1>'));
        $recent = $this->makeProject($owner, 'Baru', 'baru');
        $service->deployUpload($recent, $owner, $this->htmlUpload('<h1>Baru</h1>'));
        $active = $this->makeProject($owner, 'Aktif', 'aktif');
        $service->deployUpload($active, $owner, $this->htmlUpload('<h1>Aktif</h1>'));

        $expired->delete();
        $recent->delete();
        DB::table('projects')->where('id', $expired->id)->update(['deleted_at' => now()->subDays(30)]);
        DB::table('projects')->where('id', $recent->id)->update(['deleted_at' => now()->subDay()]);

        $expiredDirectory = $service->directory($expired, $expired->deployments()->firstOrFail());
        $this->assertDirectoryExists(dirname($expiredDirectory));

        $this->artisan('luncur:purge-trash')->assertSuccessful();

        $this->assertDatabaseMissing('projects', ['id' => $expired->id]);
        $this->assertDatabaseHas('projects', ['id' => $recent->id]);
        $this->assertDatabaseHas('projects', ['id' => $active->id]);

        // The filesystem follows the rows, otherwise the space is never freed.
        $this->assertDirectoryDoesNotExist(dirname($expiredDirectory));
        $this->assertNotNull($recent->fresh()->deleted_at);
    }

    /**
     * The feature reads the session table, so these tests run the driver that
     * production uses. Authentication goes through the real login endpoint,
     * because that is what attaches a user id to the session row — `actingAs`
     * only sets the guard, and a session it never wrote cannot be listed.
     *
     * The session cookie is then replayed by hand. A real browser sends it with
     * every request; the test client does not keep a cookie jar, so without
     * this each request would open a brand new session and "the current
     * session" would mean something different on every line.
     */
    private function seedSession(User $user, string $id, string $userAgent, string $ip): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'payload' => base64_encode(serialize([])),
            // Deliberately older than the session created by logging in, so the
            // page's ordering by recent activity is deterministic.
            'last_activity' => time() - 300,
        ]);
    }

    private function login(User $user): string
    {
        config(['session.driver' => 'database']);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);

        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        $this->withUnencryptedCookies($cookies);

        $id = DB::table('sessions')
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->value('id');

        $this->assertIsString($id, 'Logging in did not create a session row.');

        return $id;
    }

    public function test_a_user_can_see_and_end_another_session(): void
    {
        $user = User::factory()->create();
        $other = str_repeat('a', 40);

        $this->seedSession($user, $other, 'Mozilla/5.0 (Windows NT 10.0) Chrome/120', '203.0.113.9');

        $current = $this->login($user);

        $this->get(route('sessions.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/sessions')
                ->where('supported', true)
                ->has('sessions', 2)
                ->where('sessions.0.isCurrent', true)
                ->where('sessions.0.id', $current)
                ->where('sessions.1.device', 'Windows · Chrome')
                ->where('sessions.1.ipAddress', '203.0.113.9')
                ->where('sessions.1.isCurrent', false));

        $this->delete(route('sessions.destroy', ['session' => $other]))->assertRedirect();

        $this->assertDatabaseMissing('sessions', ['id' => $other]);
        $this->assertDatabaseHas('sessions', ['id' => $current]);
    }

    public function test_a_session_cannot_be_ended_by_another_account_or_by_itself(): void
    {
        $user = User::factory()->create();
        $victim = str_repeat('b', 40);
        $this->seedSession($user, $victim, 'Mozilla/5.0 (Macintosh) Safari/605', '203.0.113.10');

        $intruder = User::factory()->create();
        $this->login($intruder);

        // Somebody else's session is forbidden, not merely missing, and it
        // survives the attempt.
        $this->delete(route('sessions.destroy', ['session' => $victim]))
            ->assertForbidden();
        $this->assertDatabaseHas('sessions', ['id' => $victim]);

        // A fresh test would be needed to log in as the owner now, because the
        // test client keeps one session cookie at a time; the owner's own case
        // is covered by the current-session guard below.
        $own = DB::table('sessions')->where('user_id', $intruder->id)->value('id');
        $this->assertIsString($own);

        // Ending the session in use is the sign-out button's job, not this one.
        $this->delete(route('sessions.destroy', ['session' => $own]))
            ->assertForbidden();
        $this->assertDatabaseHas('sessions', ['id' => $own]);
    }

    public function test_ending_all_other_sessions_keeps_the_current_one(): void
    {
        $user = User::factory()->create();
        $current = $this->login($user);

        $seeded = [str_repeat('c', 40), str_repeat('d', 40)];
        foreach ($seeded as $id) {
            $this->seedSession($user, $id, 'Mozilla/5.0 (Linux) Firefox/120', '203.0.113.11');
        }

        $this->delete(route('sessions.destroy-others'))->assertRedirect();

        foreach ($seeded as $id) {
            $this->assertDatabaseMissing('sessions', ['id' => $id]);
        }

        $this->assertDatabaseHas('sessions', ['id' => $current]);
    }

    public function test_the_session_page_says_so_when_the_driver_cannot_list_sessions(): void
    {
        // The test suite runs the array driver, which stores nothing in the
        // table the page reads. Saying so beats showing a permanently empty list.
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('sessions.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/sessions')
                ->where('supported', false)
                ->has('sessions', 0));
    }

    /**
     * Ownership is proven by reading DNS, never by accepting what the visitor
     * typed. The resolver is replaced so the test does not depend on a live
     * network, and the three outcomes are kept distinct: could not look,
     * looked and found nothing, looked and found the record.
     */
    private function fakeDns(?array $records): void
    {
        $this->app->instance(DnsTxtResolver::class, new class($records) extends DnsTxtResolver
        {
            /** @param list<string>|null $records */
            public function __construct(private ?array $records) {}

            public function txtRecords(string $name): ?array
            {
                return $this->records;
            }
        });
    }

    public function test_a_domain_cannot_be_verified_when_dns_cannot_be_queried(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Dns mati', 'dns-mati');
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'mati.test');

        $this->fakeDns(null);

        $this->actingAs($owner)
            ->post(route('domains.verify', [$project, $domain]))
            ->assertSessionHas('error')
            ->assertSessionMissing('success');

        // A resolver that could not run is not evidence of anything.
        $this->assertSame('pending', $domain->fresh()->status);
        $this->assertNull($domain->fresh()->verified_at);
    }

    public function test_a_domain_is_not_verified_by_a_record_the_visitor_typed(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Dns salah', 'dns-salah');
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'salah.test');
        $expected = $domain->verificationRecord()['value'];

        $this->fakeDns(['luncur-verify=token-milik-orang-lain']);

        // The correct value is submitted in the request, but DNS disagrees, and
        // DNS is what decides.
        $this->actingAs($owner)
            ->post(route('domains.verify', [$project, $domain]), ['records' => [$expected]])
            ->assertSessionHasErrors('domain');

        $this->assertSame('pending', $domain->fresh()->status);
        $this->assertNotNull($domain->fresh()->last_error);
    }

    public function test_a_domain_is_verified_when_dns_shows_the_record(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Dns benar', 'dns-benar');
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'benar.test');

        $this->fakeDns([$domain->verificationRecord()['value']]);

        $this->actingAs($owner)
            ->post(route('domains.verify', [$project, $domain]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $verified = $domain->fresh();
        $this->assertSame('verified', $verified->status);
        $this->assertNotNull($verified->verified_at);
        $this->assertNull($verified->last_error);
    }

    public function test_a_domain_host_is_normalized_or_rejected(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Host', 'host');

        foreach (['bukan host', '-contoh.test', 'contoh', 'contoh..test'] as $host) {
            $this->actingAs($owner)
                ->from(route('projects.show', $project))
                ->post(route('domains.store', $project), ['host' => $host])
                ->assertSessionHasErrors('host');
        }

        $this->assertSame(0, $project->customDomains()->count());

        // A pasted URL is a normal way to supply a host, so the scheme is
        // stripped rather than rejected.
        $this->actingAs($owner)
            ->from(route('projects.show', $project))
            ->post(route('domains.store', $project), ['host' => 'HTTPS://Contoh.Test/'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['contoh.test'], $project->customDomains()->pluck('host')->all());
    }

    public function test_a_user_can_mint_a_token_from_the_settings_page(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Token', 'token');

        $this->actingAs($owner)->get(route('tokens.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/tokens')
                ->has('tokens', 0)
                ->has('projects', 1)
                ->where('plaintext', null));

        $this->actingAs($owner)
            ->post(route('tokens.store'), [
                'name' => 'CI produksi',
                'scopes' => [ApiToken::SCOPE_DEPLOY, ApiToken::SCOPE_PUBLISH],
                'project_id' => $project->id,
                'ttl_days' => 30,
            ])
            ->assertSessionHasNoErrors();

        $token = $owner->apiTokens()->firstOrFail();
        $this->assertSame(['deploy', 'publish'], $token->scopes);
        $this->assertSame($project->id, $token->project_id);
        $this->assertNotNull($token->expires_at);
        $this->assertDatabaseHas('activity_events', ['action' => 'api_token_created']);

        // The plaintext is handed over once, on the response that created it,
        // and the stored row keeps only a hash.
        $plaintext = session('api_token_plaintext');
        $this->assertIsString($plaintext);
        $this->assertStringStartsWith('lnc_', $plaintext);
        $this->assertDatabaseMissing('api_tokens', ['token_hash' => $plaintext]);
        $this->assertSame(hash('sha256', $plaintext), $token->token_hash);

        // The value survives exactly one redirect, so it can be shown on the
        // page the user lands on, and is gone after that.
        $this->get(route('tokens.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('plaintext', $plaintext));

        $this->get(route('tokens.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('plaintext', null));
    }

    public function test_the_minted_token_actually_authenticates_the_api(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Pakai', 'pakai');

        $this->actingAs($owner)->post(route('tokens.store'), [
            'name' => 'Pipeline',
            'scopes' => [ApiToken::SCOPE_READ, ApiToken::SCOPE_DEPLOY],
            'project_id' => $project->id,
        ])->assertSessionHasNoErrors();

        $plaintext = session('api_token_plaintext');
        $this->assertIsString($plaintext);

        $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->getJson('/api/projects/'.$project->id)
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->postJson('/api/projects/'.$project->id.'/deployments', [
                'upload' => $this->htmlUpload('<h1>Dari token UI</h1>'),
            ])
            ->assertCreated();

        $this->assertSame(1, $project->deployments()->count());
        $this->assertNotNull($owner->apiTokens()->firstOrFail()->last_used_at);

        // Publishing needs its own scope, so this token is refused there.
        $this->withHeader('Authorization', 'Bearer '.$plaintext)
            ->postJson('/api/projects/'.$project->id.'/publish', [
                'deployment_id' => $project->deployments()->firstOrFail()->id,
            ])
            ->assertForbidden();
    }

    public function test_a_token_cannot_be_created_for_another_accounts_project(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = $this->makeProject($owner, 'Milik', 'milik');

        $this->actingAs($intruder)
            ->post(route('tokens.store'), [
                'name' => 'Curi',
                'scopes' => [ApiToken::SCOPE_DEPLOY],
                'project_id' => $project->id,
            ])
            ->assertNotFound();

        $this->assertSame(0, $intruder->apiTokens()->count());
    }

    public function test_a_token_is_rejected_when_its_input_is_not_a_real_scope(): void
    {
        $owner = User::factory()->create();

        // No scope at all, and a scope that is not part of the contract. The
        // error names the offending entry so the form can point at it.
        $this->actingAs($owner)
            ->post(route('tokens.store'), ['name' => 'Buruk', 'scopes' => []])
            ->assertSessionHasErrors('scopes');

        foreach ([['admin'], ['deploy', 'admin']] as $scopes) {
            $this->actingAs($owner)
                ->post(route('tokens.store'), ['name' => 'Buruk', 'scopes' => $scopes])
                ->assertSessionHasErrors('scopes.'.(count($scopes) - 1));
        }

        $this->assertSame(0, $owner->apiTokens()->count());
    }

    public function test_revoking_a_token_from_the_settings_page_stops_it_working(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Cabut', 'cabut');

        $created = app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: null,
            name: 'Cabut',
            scopes: [ApiToken::SCOPE_READ],
            ttlDays: null,
        );

        $this->withHeader('Authorization', 'Bearer '.$created['plaintext'])
            ->getJson('/api/projects/'.$project->id)
            ->assertOk();

        $this->actingAs($owner)
            ->delete(route('tokens.destroy', ['token' => $created['token']->id]))
            ->assertRedirect();

        $this->withHeader('Authorization', 'Bearer '.$created['plaintext'])
            ->getJson('/api/projects/'.$project->id)
            ->assertUnauthorized();

        $this->assertNotNull($created['token']->fresh()->revoked_at);
    }

    public function test_another_account_cannot_revoke_a_token_it_does_not_own(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $created = app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: null,
            name: 'Punya orang lain',
            scopes: [ApiToken::SCOPE_READ],
            ttlDays: null,
        );

        $this->actingAs($intruder)
            ->delete(route('tokens.destroy', ['token' => $created['token']->id]))
            ->assertSessionHasErrors('token');

        $this->assertNull($created['token']->fresh()->revoked_at);
    }

    public function test_restoring_selected_files_copies_only_those_files(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Pulih', 'pulih');
        $service = app(SiteDeploymentService::class);

        $old = $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Lama</h1>',
            'gaya.css' => 'body{color:red}',
        ]));

        // A later revision changes both files.
        $service->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<h1>Baru</h1>',
            'gaya.css' => 'body{color:blue}',
        ]));

        $this->actingAs($owner)
            ->post(route('deployments.restore', [$project, $old]), [
                'paths' => ['gaya.css'],
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertSessionHasNoErrors();

        $working = $project->fresh()->workingDeployment;
        $directory = $service->directory($project, $working);

        // The chosen file comes from the old revision; the other keeps the
        // newer content instead of being reverted along with it.
        $this->assertSame('body{color:red}', File::get($directory.'/gaya.css'));
        $this->assertSame('<h1>Baru</h1>', File::get($directory.'/index.html'));
    }

    public function test_a_restore_from_a_stale_tab_is_refused(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Basi', 'basi');
        $service = app(SiteDeploymentService::class);

        $first = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        $second = $service->deployUpload($project, $owner, $this->htmlUpload('<h1>Dua</h1>'));

        $staleVersion = $project->fresh()->lock_version;

        // Another action moves the project on.
        $this->actingAs($owner)->post(route('files.store', $project), [
            'path' => 'catatan.txt',
            'content' => 'kerja lain',
            'base_version' => $staleVersion,
        ])->assertSessionHasNoErrors();

        $newer = $project->fresh()->working_deployment_id;
        $this->assertNotSame($second->id, $newer);

        $this->actingAs($owner)
            ->post(route('deployments.restore', [$project, $first]), [
                'paths' => ['index.html'],
                'base_version' => $staleVersion,
            ])
            ->assertSessionHasErrors('base_version');

        // The newer revision is still the working copy.
        $this->assertSame($newer, $project->fresh()->working_deployment_id);
    }

    public function test_the_deployment_endpoint_is_rate_limited(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Batas', 'batas');

        // The limit exists so one account cannot make the machine hash archives
        // without bound. The response is the standard 429, not a silent drop.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->actingAs($owner)
                ->post(route('deployments.store', $project), [
                    'upload' => $this->htmlUpload('<h1>Ke-'.$attempt.'</h1>'),
                ])
                ->assertSessionHasNoErrors();
        }

        $this->actingAs($owner)
            ->post(route('deployments.store', $project), [
                'upload' => $this->htmlUpload('<h1>Terlalu sering</h1>'),
            ])
            ->assertStatus(429);

        $this->assertSame(10, $project->deployments()->count());
    }

    public function test_email_verification_is_enforced_only_when_it_can_be_delivered(): void
    {
        $unverified = User::factory()->unverified()->create();
        $project = $this->makeProject($unverified, 'Verifikasi', 'verifikasi');

        // Locally the mailer writes to a log, so a verification link cannot
        // arrive; enforcing the check there would lock the owner out.
        config(['luncur.require_email_verification' => false]);
        $this->actingAs($unverified)->get(route('projects.show', $project))->assertOk();

        config(['luncur.require_email_verification' => true]);
        $this->actingAs($unverified)
            ->get(route('projects.show', $project))
            ->assertRedirect(route('verification.notice'));

        // A verified account is unaffected either way.
        $verified = User::factory()->create();
        $this->actingAs($verified)->get(route('dashboard'))->assertOk();
    }

    public function test_the_public_url_follows_the_configured_content_origin(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Alamat', 'alamat');

        config(['luncur.content_origin' => '']);
        $this->assertSame(rtrim(url('/'), '/').'/s/alamat/', $project->publicUrl());

        // A configured origin replaces the application origin, and no amount of
        // trailing slashes may leak into the joined path.
        config(['luncur.content_origin' => 'https://konten.luncur.test']);
        $this->assertSame('https://konten.luncur.test/s/alamat/', $project->publicUrl());

        config(['luncur.content_origin' => 'https://konten.luncur.test/']);
        $this->assertSame('https://konten.luncur.test/s/alamat/', $project->publicUrl());
    }

    /**
     * The defect this migration repairs cannot be reproduced by running the
     * migrations, because the broken file has already been corrected. The wrong
     * table is rebuilt by hand, then the repair is run against it.
     */
    public function test_the_repair_migration_fixes_a_wrong_actor_foreign_key(): void
    {
        Schema::drop('operations');

        DB::statement('create table "operations" (
            "id" varchar not null,
            "project_id" varchar,
            "actor_id" integer not null,
            "idempotency_key" varchar not null,
            "action" varchar not null,
            "fingerprint" varchar not null,
            "status" varchar not null default \'succeeded\',
            "result" text not null,
            "created_at" datetime,
            "updated_at" datetime,
            foreign key("project_id") references "projects"("id") on delete cascade,
            foreign key("actor_id") references "actors"("id") on delete cascade,
            primary key ("id")
        )');

        $owner = User::factory()->create();

        // Against the broken schema not even a row can be written, which is how
        // the defect surfaced: the first idempotent API call failed outright.
        $this->expectException(QueryException::class);

        try {
            $this->insertOperation($owner->id, 'lama');
        } finally {
            $migration = require database_path('migrations/2026_09_22_184000_repair_operations_actor_key.php');
            $migration->up();

            $targets = collect(DB::select("pragma foreign_key_list('operations')"))
                ->keyBy('from')
                ->map(fn (object $key): string => (string) $key->table);

            // The key now points at the real table.
            $this->assertSame('users', $targets['actor_id'] ?? null);

            // The unique key is back, so a replayed idempotency key still
            // collides instead of duplicating work.
            $this->insertOperation($owner->id, 'run-1');
            $this->assertDatabaseHas('operations', ['idempotency_key' => 'run-1']);
            $this->insertOperation($owner->id, 'run-1');
        }
    }

    private function insertOperation(int $actorId, string $key): void
    {
        DB::table('operations')->insert([
            'id' => (string) Str::ulid(),
            'project_id' => null,
            'actor_id' => $actorId,
            'idempotency_key' => $key,
            'action' => 'deploy',
            'fingerprint' => str_repeat('a', 64),
            'status' => 'succeeded',
            'result' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The consistency report decides what `prune()` is allowed to delete, so a
     * false "orphan" is not a cosmetic bug: it authorises deleting live content.
     * Directory paths taken from disk and paths assembled from IDs must compare
     * equal on every platform.
     */
    public function test_a_live_deployment_is_never_reported_as_an_orphan(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Konsisten', 'konsisten');
        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload(['index.html' => '<h1>Hidup</h1>', 'gaya.css' => 'body{}']),
        );

        $service = app(StorageMaintenanceService::class);
        $report = $service->inspect();

        $this->assertSame([], $report['orphan_directories']);
        $this->assertSame([], $report['missing_directories']);
        $this->assertSame([], $report['incomplete_directories']);

        // Pruning must leave the live revision on disk, whatever the age.
        $service->prune(0);

        $directory = app(SiteDeploymentService::class)->directory($project, $deployment);
        $this->assertDirectoryExists($directory);
        $this->assertFileExists($directory.DIRECTORY_SEPARATOR.'index.html');
    }

    public function test_a_directory_with_no_row_is_reported_and_reclaimed(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Yatim', 'yatim');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Nyata</h1>'));

        // A directory left behind by a crash: no row refers to it.
        $orphan = storage_path('app/private/sites/'.$project->id.'/01m0000000000000000000000');
        File::ensureDirectoryExists($orphan);
        File::put($orphan.DIRECTORY_SEPARATOR.'index.html', '<h1>Yatim</h1>');

        $service = app(StorageMaintenanceService::class);
        $report = $service->inspect();

        $this->assertCount(1, $report['orphan_directories']);

        $service->prune(0);

        $this->assertDirectoryDoesNotExist($orphan);
        $this->assertSame([], $service->inspect()['orphan_directories']);
    }

    public function test_a_release_note_is_stored_and_shown_on_the_project(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Catatan', 'catatan');
        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->htmlUpload('<h1>Catatan</h1>'),
        );

        $this->actingAs($owner)
            ->post(route('deployments.publish', [$project, $deployment]), [
                'base_version' => $project->fresh()->lock_version,
                'note' => 'Perbaikan halaman kontak.',
            ])
            ->assertSessionHasNoErrors();

        $release = $project->fresh()->publishedRelease;
        $this->assertSame('Perbaikan halaman kontak.', $release?->note);

        // The note is part of what the project page reports, so it survives a
        // reload rather than living only in the redirect's flash message.
        $this->actingAs($owner)->get(route('projects.show', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('project.publishedRelease.note', 'Perbaikan halaman kontak.'));

        $this->assertDatabaseHas('activity_events', [
            'project_id' => $project->id,
            'action' => 'publish',
        ]);
    }

    public function test_a_share_counts_one_visit_per_page_not_per_asset(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Kunjungan', 'kunjungan');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<link rel="stylesheet" href="/gaya.css"><h1>Hai</h1>',
            'gaya.css' => 'body{}',
        ]));

        $created = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $deployment->id,
            label: 'Klien',
            ttlDays: 7,
        );

        $token = $created['token'];

        // One page view: the document plus its stylesheet.
        $this->get('/sh/'.$token.'/')->assertOk();
        $this->get('/sh/'.$token.'/gaya.css')->assertOk();

        $share = $created['share']->fresh();
        $this->assertSame(1, $share->access_count);
        $this->assertNotNull($share->last_accessed_at);

        // A second view is a second visit.
        $this->get('/sh/'.$token.'/')->assertOk();
        $this->assertSame(2, $created['share']->fresh()->access_count);
    }

    public function test_the_doctor_fails_when_mail_cannot_be_delivered(): void
    {
        // A log mailer is reported as a failure, not as a warning: registration
        // recovery would silently go nowhere, and the operator needs to know
        // before users start locking themselves out.
        config([
            'mail.default' => 'log',
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://luncur.test',
        ]);

        // The report is read as one string: a table row is only meaningful
        // together with its status, so both are asserted against the same text.
        $exit = Artisan::call('luncur:doctor');
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Pengiriman email', $output);
        $this->assertStringContainsString('GAGAL', $output);
        $this->assertStringContainsString('MAIL_MAILER=log', $output);
    }

    public function test_the_doctor_passes_on_a_fully_configured_install(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.from.address' => 'halo@luncur.test',
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://luncur.test',
            'session.secure' => true,
            'luncur.content_origin' => 'https://konten.luncur.test',
        ]);

        $exit = Artisan::call('luncur:doctor');
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('https://konten.luncur.test', $output);
        $this->assertStringNotContainsString('GAGAL', $output);
    }

    public function test_the_operator_and_storage_pages_are_limited_to_their_audience(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $owner = User::factory()->create();
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $project = $this->makeProject($owner, 'Tilik', 'tilik');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Tilik</h1>'));

        $this->actingAs($operator)->get(route('operator.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('operator/index')
                ->has('projects', 1));

        // Storage is per account, so an operator sees only their own usage —
        // being an operator does not widen access to another account's files.
        $this->actingAs($operator)->get(route('storage.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('storage/index')
                ->has('projects', 0));

        $this->actingAs($owner)->get(route('storage.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('storage/index')
                ->has('projects', 1));

        $this->actingAs($owner)->get(route('operator.index'))->assertForbidden();
    }
}
