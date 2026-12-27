<?php

namespace Tests\Feature;

use App\Jobs\ProcessDeploymentJob;
use App\Models\ActivityEvent;
use App\Models\ApiToken;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\DeploymentArchiveService;
use App\Services\DeploymentAssetService;
use App\Services\DeploymentCommitter;
use App\Services\DeploymentFilePlanner;
use App\Services\DeploymentSnapshotService;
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
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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
        config(['filesystems.disks.local.root' => $this->testStoragePath.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private']);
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

    /**
     * A failed attempt must leave the parked archive alone, or the retry has
     * nothing to unpack: it used to be deleted in a `finally`, so the second
     * attempt returned quietly and the queue recorded the job as successful
     * with no revision to show for it.
     */
    public function test_a_retry_after_a_transient_failure_still_produces_the_revision(): void
    {
        config(['luncur.queue_deployments' => true, 'queue.default' => 'database']);
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Ulang', 'ulang');

        $this->actingAs($owner)
            ->post(route('deployments.store', $project), [
                'upload' => $this->zipUpload(['index.html' => '<h1>Ulang</h1>']),
            ])
            ->assertSessionHasNoErrors();

        $reserved = $project->deployments()->latest('id')->firstOrFail();
        $parked = null;
        foreach (Storage::disk('local')->files('deployments/incoming') as $path) {
            $parked = $path;
            break;
        }
        $this->assertNotNull($parked, 'Upload was not parked for the worker.');

        // The first attempt hits a transient fault; the second one is handed the
        // same archive, which is the whole point of asking for a retry.
        $service = new class extends SiteDeploymentService
        {
            /**
             * Resolve the collaborators instead of listing them, so adding a
             * collaborator to the service does not break this test double.
             */
            public function __construct()
            {
                parent::__construct(
                    app(DeploymentArchiveService::class),
                    app(DeploymentFilePlanner::class),
                    app(DeploymentCommitter::class),
                    app(DeploymentSnapshotService::class),
                    app(DeploymentAssetService::class),
                );
            }

            public int $calls = 0;

            public function prepareReservedDeployment(
                Deployment $deployment,
                UploadedFile $upload,
                ?Project $project = null,
            ): Deployment {
                if (++$this->calls === 1) {
                    throw new RuntimeException('Gangguan sesaat pada penyimpanan.');
                }

                return parent::prepareReservedDeployment($deployment, $upload, $project);
            }
        };

        $job = new ProcessDeploymentJob(
            deploymentId: $reserved->id,
            actorId: $owner->id,
            storedPath: $parked,
            originalName: 'site.zip',
        );

        try {
            $job->handle($service);
            $this->fail('The first attempt was expected to fail.');
        } catch (RuntimeException) {
            // The worker will release the job and try again.
        }

        $this->assertTrue(Storage::disk('local')->exists($parked));
        $this->assertTrue($reserved->fresh()->isProcessing());

        $job->handle($service);

        $finished = $reserved->fresh();
        $this->assertTrue($finished->isReady());
        $this->assertSame(1, $finished->file_count);
        $this->assertSame(1, $project->deployments()->count());
        $this->assertFalse(Storage::disk('local')->exists($parked));
    }

    /**
     * A rejection is permanent, so the queue has to record it: the attempts are
     * spent, the reason is logged, and the parked archive goes away.
     */
    public function test_an_exhausted_queued_upload_is_recorded_as_a_failure(): void
    {
        config(['luncur.queue_deployments' => true, 'queue.default' => 'database']);
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Gagal', 'gagal');

        // The request never opens the archive, so a ZIP without an entry point
        // is accepted here and rejected by the worker.
        $this->actingAs($owner)
            ->post(route('deployments.store', $project), [
                'upload' => $this->zipUpload(['about.html' => '<h1>Tentang</h1>']),
            ])
            ->assertSessionHasNoErrors();

        $reserved = $project->deployments()->latest('id')->firstOrFail();
        $parked = null;
        foreach (Storage::disk('local')->files('deployments/incoming') as $path) {
            $parked = $path;
            break;
        }
        $this->assertNotNull($parked, 'Upload was not parked for the worker.');

        $job = new ProcessDeploymentJob(
            deploymentId: $reserved->id,
            actorId: $owner->id,
            storedPath: $parked,
            originalName: 'site.zip',
        );

        try {
            $job->handle(app(SiteDeploymentService::class));
            $this->fail('An archive without index.html was expected to be rejected.');
        } catch (ValidationException) {
            // The revision explains itself and the worker tries once more.
        }

        $this->assertTrue(Storage::disk('local')->exists($parked));
        $this->assertTrue($reserved->fresh()->isFailed());

        // Only the exhausted attempts take the archive away.
        $job->failed(new RuntimeException('Revisi tidak dapat disiapkan.'));
        $this->assertFalse(Storage::disk('local')->exists($parked));
    }

    /**
     * A revision that never committed has no directory, and that is normal.
     * Reporting it as loss made the doctor's verdict useless: every rejected
     * upload and every in-flight one counted as data loss.
     */
    public function test_revisions_without_a_directory_are_only_loss_when_they_are_ready(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Kosong', 'kosong');
        $deployments = app(SiteDeploymentService::class);
        $ready = $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Ada</h1>'));

        $pending = $deployments->createProcessingDeployment(
            project: $project,
            actor: $owner,
            source: 'upload',
            originalName: 'site.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 2048,
        );
        $deployments->failDeployment($pending, 'Revisi tidak dapat disiapkan.');

        $this->assertSame(
            [],
            app(StorageMaintenanceService::class)->inspect()['missing_directories'],
        );

        Artisan::call('luncur:doctor');
        $this->assertMatchesRegularExpression('/Konsistensi berkas\s*\|\s*OK/', $this->doctorOutput());

        // A revision the database calls ready and the disk does not is loss.
        File::deleteDirectory($deployments->directory($project, $ready));

        $this->assertSame(
            [storage_path("app/private/sites/{$project->id}/{$ready->id}")],
            app(StorageMaintenanceService::class)->inspect()['missing_directories'],
        );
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

    public function test_a_worker_cannot_commit_a_revision_after_the_reaper_failed_it(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Race', 'race');
        $deployment = app(SiteDeploymentService::class)->createProcessingDeployment(
            project: $project,
            actor: $owner,
            source: 'upload',
            originalName: 'race.zip',
            expectedVersion: null,
            note: null,
            reservedSize: 1024,
        );
        $deployment->forceFill(['status' => Deployment::STATUS_FAILED, 'reserved_size' => 0])->save();
        $staging = app(DeploymentArchiveService::class)->makeStagingDirectory();
        File::put($staging.DIRECTORY_SEPARATOR.'index.html', '<h1>late</h1>');

        try {
            $this->expectException(ValidationException::class);
            app(DeploymentCommitter::class)->commitStaging($deployment->fresh(), $project->fresh(), $staging);
        } finally {
            File::deleteDirectory($staging);
        }

        $this->assertTrue($deployment->fresh()->isFailed());
        $this->assertSame(0, $deployment->fresh()->files()->count());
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

    /**
     * Only a page that was actually served is a visit.
     *
     * Counting happened before the response was known, so a request for a
     * missing page under static routing inflated the figure the owner reads,
     * and an explicitly named `.html` page was treated as an asset, so a
     * multi-page share reported fewer views than it had.
     */
    public function test_a_share_counts_a_named_page_and_not_a_missing_one(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hitung', 'hitung');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload([
            'index.html' => '<a href="/halaman.html">Halaman</a>',
            'halaman.html' => '<h1>Halaman kedua</h1>',
        ]));

        $created = app(ProjectAccessService::class)->share(
            project: $project,
            actor: $owner,
            deploymentId: $deployment->id,
            label: 'Klien',
            ttlDays: 7,
        );

        $token = $created['token'];

        $this->get('/sh/'.$token.'/')->assertOk();
        $this->assertSame(1, $created['share']->fresh()->access_count);

        // A page with an explicit .html name is a page, not an asset.
        $this->get('/sh/'.$token.'/halaman.html')->assertOk();
        $this->assertSame(2, $created['share']->fresh()->access_count);

        // A path the revision does not contain is not a visit.
        $this->get('/sh/'.$token.'/tidak-ada.html')->assertNotFound();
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

    public function test_production_defaults_protect_sessions_and_accounts_when_copying_the_example_environment(): void
    {
        $server = $_SERVER;
        $environment = $_ENV;

        try {
            $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'production';
            $_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = 'true';
            $_SERVER['SESSION_SECURE_COOKIE'] = $_ENV['SESSION_SECURE_COOKIE'] = 'false';
            $_SERVER['LUNCUR_REQUIRE_EMAIL_VERIFICATION'] = $_ENV['LUNCUR_REQUIRE_EMAIL_VERIFICATION'] = '';

            $this->assertFalse((require config_path('app.php'))['debug']);
            $this->assertTrue((require config_path('session.php'))['secure']);
            $this->assertTrue((require config_path('luncur.php'))['require_email_verification']);

            $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'local';

            $this->assertTrue((require config_path('app.php'))['debug']);
            $this->assertFalse((require config_path('session.php'))['secure']);
            $this->assertFalse((require config_path('luncur.php'))['require_email_verification']);
        } finally {
            $_SERVER = $server;
            $_ENV = $environment;
        }
    }

    public function test_production_check_rejects_a_development_environment(): void
    {
        config([
            'app.env' => 'local',
            'app.debug' => true,
            'app.url' => 'http://localhost',
            'session.secure' => false,
            'mail.default' => 'unknown',
            'mail.from.address' => 'hello@example.com',
            'luncur.require_email_verification' => false,
            'luncur.content_origin' => '',
        ]);

        $this->assertSame(1, Artisan::call('luncur:doctor', ['--production' => true]));
        $output = $this->doctorOutput();

        foreach (['Mode aplikasi', 'Debug', 'Alamat aplikasi', 'Paksa HTTPS', 'Pengiriman email', 'Alamat pengirim', 'Wajib verifikasi email', 'Origin konten terpisah'] as $label) {
            $this->assertMatchesRegularExpression('/'.$label.'\s*\|\s*GAGAL/', $output);
        }
    }

    #[DataProvider('invalidContentOrigins')]
    public function test_production_rejects_an_unsafe_content_origin(string $origin): void
    {
        config([
            'app.env' => 'production',
            'app.url' => 'https://luncur.test',
            'app.debug' => false,
            'session.secure' => true,
            'mail.default' => 'smtp',
            'mail.from.address' => 'halo@luncur.test',
            'luncur.require_email_verification' => true,
            'luncur.content_origin' => $origin,
        ]);

        $this->assertSame(1, Artisan::call('luncur:doctor'));
        $this->assertMatchesRegularExpression('/Origin konten terpisah\s*\|\s*GAGAL/', $this->doctorOutput());
    }

    /** @return array<string, array{string}> */
    public static function invalidContentOrigins(): array
    {
        return [
            'same host' => ['https://LUNCUR.test:8443'],
            'insecure' => ['http://konten.test'],
            'missing host' => ['https://'],
            'credentials' => ['https://user@konten.test'],
            'path' => ['https://konten.test/sites'],
        ];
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
            'luncur.require_email_verification' => true,
        ]);

        $exit = Artisan::call('luncur:doctor', ['--production' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('https://konten.luncur.test', $output);
        $this->assertStringNotContainsString('GAGAL', $output);
    }

    /**
     * Counting a relation inside a list instead of in the query itself adds one
     * round trip per row, which is how the operator panel was originally
     * written. The count is asserted, not the timing, so the regression fails
     * here rather than as a slow page in production.
     *
     * @param  list<string>  $slugs
     */
    #[DataProvider('listPages')]
    public function test_a_list_page_uses_a_fixed_number_of_queries(
        string $route,
        string $role,
        array $slugs,
    ): void {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $viewer = $role === 'operator'
            ? User::factory()->create(['email' => 'operator@example.test'])
            : User::factory()->create();

        // Each load is measured twice and the second figure is used: entitlement
        // and quota lookups are cached on first read, so a cold load costs one
        // query more regardless of how many rows there are. Comparing cold
        // figures would flag that one-time cache fill as an N+1.
        $this->queriesFor($viewer, $route, ['satu', 'dua']);
        $baseline = $this->queriesFor($viewer, $route, ['satu', 'dua']);

        $this->queriesFor($viewer, $route, $slugs);

        $this->assertSame(
            $baseline,
            $this->queriesFor($viewer, $route, $slugs),
            "Halaman {$route} kembali ke N+1: jumlah kueri bertambah bersama daftar.",
        );
    }

    /**
     * @param  list<string>  $slugs
     */
    private function queriesFor(User $viewer, string $route, array $slugs): int
    {
        foreach ($slugs as $slug) {
            if (Project::where('slug', $slug)->exists()) {
                continue;
            }

            $owner = User::factory()->create();
            $project = $this->makeProject($owner, $slug, $slug);
            app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Proyek</h1>'));
        }

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $this->actingAs($viewer)->get(route($route))->assertOk();

        $count = count(DB::connection()->getQueryLog());
        DB::connection()->disableQueryLog();

        return $count;
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function listPages(): array
    {
        return [
            'panel operator' => ['operator.index', 'operator', ['satu', 'dua', 'tiga', 'empat', 'lima']],
            'halaman penyimpanan' => ['storage.index', 'operator', ['satu', 'dua', 'tiga', 'empat', 'lima']],
            'dasbor' => ['dashboard', 'owner', ['satu', 'dua', 'tiga']],
        ];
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
                ->has('projects', 1)
                ->has('accounts')
                ->has('planOptions')
                ->has('audit'));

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

    /**
     * The maintenance pass deletes files. Scoped to the caller it can only
     * reach that account's own site directories; the platform-wide sweep is an
     * operator action, because a leftover directory under another account's
     * project is not the caller's to delete.
     */
    public function test_a_scoped_prune_cannot_touch_another_accounts_leftovers(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $this->makeProject($owner, 'Milik', 'milik');
        $foreign = $this->makeProject($other, 'Orang lain', 'orang-lain');
        $deployments = app(SiteDeploymentService::class);
        $mine = $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Milik</h1>'));
        $theirs = $deployments->deployUpload($foreign, $other, $this->htmlUpload('<h1>Lain</h1>'));

        // A crash left unreferenced revision directories behind in both
        // accounts, old enough that no pass would keep them.
        $mineOrphans = [
            dirname($deployments->directory($project, $mine)).DIRECTORY_SEPARATOR.str_repeat('a', 26),
            dirname($deployments->directory($project, $mine)).DIRECTORY_SEPARATOR.str_repeat('c', 26),
        ];
        $theirOrphan = dirname($deployments->directory($foreign, $theirs))
            .DIRECTORY_SEPARATOR.str_repeat('b', 26);

        foreach ([...$mineOrphans, $theirOrphan] as $orphan) {
            File::ensureDirectoryExists($orphan);
            File::put($orphan.DIRECTORY_SEPARATOR.'index.html', '<h1>Yatim</h1>');
            touch($orphan, time() - 7200);
        }

        $staleStaging = storage_path('app/private/staging/'.str_repeat('a', 26));
        File::ensureDirectoryExists($staleStaging);
        touch($staleStaging, time() - 7200);

        // Scoped at the service level: the caller's own leftover goes, and
        // nothing that cannot be attributed to the caller is touched.
        $maintenance = app(StorageMaintenanceService::class);
        $maintenance->prune(3600, $owner->id);

        $this->assertDirectoryDoesNotExist($mineOrphans[0]);
        $this->assertDirectoryExists($theirOrphan);
        $this->assertDirectoryExists($staleStaging);

        // The ordinary pass cleans the caller's own leftover and leaves the
        // other account's alone.
        $this->actingAs($owner)->post(route('storage.prune'))->assertSessionHas('success');
        $this->assertDirectoryDoesNotExist($mineOrphans[1]);
        $this->assertDirectoryExists($theirOrphan);
        $this->assertDirectoryExists($deployments->directory($foreign, $theirs));

        // The platform-wide pass is not reachable without the operator gate.
        $this->actingAs($owner)->post(route('operator.storage.prune'))->assertForbidden();
        $this->assertDirectoryExists($theirOrphan);

        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);

        $this->actingAs($operator)->post(route('operator.storage.prune'))->assertSessionHas('success');
        $this->assertDirectoryDoesNotExist($theirOrphan);
        $this->assertDirectoryDoesNotExist($staleStaging);

        // Live content survives the platform-wide pass too.
        $this->assertDirectoryExists($deployments->directory($project, $mine));
        $this->assertDirectoryExists($deployments->directory($foreign, $theirs));
    }

    /**
     * A scoped report says nothing about the shared areas: staging, exports,
     * backups, and parked uploads are named with random ULIDs, so nothing
     * proves which account they belonged to. The verdict has to count every
     * category the report carries, including the ones it can never fill.
     */
    public function test_a_scoped_inspection_reports_nothing_it_cannot_attribute(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $project = $this->makeProject($owner, 'Tertinggal', 'tertinggal');
        $foreign = $this->makeProject($other, 'Asing', 'asing');
        $deployments = app(SiteDeploymentService::class);
        $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Ada</h1>'));
        $foreignDeployment = $deployments->deployUpload($foreign, $other, $this->htmlUpload('<h1>Asing</h1>'));

        // Another account's leftover revision directory, plus one artefact in
        // every shared area, all old enough for a platform pass to remove.
        $foreignOrphan = dirname($deployments->directory($foreign, $foreignDeployment))
            .DIRECTORY_SEPARATOR.str_repeat('f', 26);
        File::ensureDirectoryExists($foreignOrphan);
        touch($foreignOrphan, time() - 7200);

        $staleDirectory = storage_path('app/private/staging/'.str_repeat('a', 26));
        File::ensureDirectoryExists($staleDirectory);
        touch($staleDirectory, time() - 7200);

        $staleFiles = [
            storage_path('app/private/deployments/incoming/'.str_repeat('d', 26).'-site.zip'),
            storage_path('app/private/exports/deployment-lama'),
            storage_path('app/private/backups/project-backup-lama'),
        ];

        foreach ($staleFiles as $path) {
            File::ensureDirectoryExists(dirname($path));
            file_put_contents($path, 'zip');
            touch($path, time() - 7200);
        }

        $this->actingAs($owner)->post(route('storage.inspect'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'konsisten'))
            ->assertSessionHas('maintenance', function (array $counts): bool {
                // Every category the page can show is carried, even when a
                // scoped run can only ever leave it at zero.
                $keys = array_keys($counts);
                sort($keys);

                return $keys === [
                    'cleaned', 'incomplete_directories', 'kept', 'missing_directories',
                    'orphan_directories', 'orphan_project_directories', 'stale_backups',
                    'stale_exports', 'stale_incoming', 'stale_staging',
                ]
                    && $counts['stale_staging'] === 0
                    && $counts['stale_exports'] === 0
                    && $counts['stale_backups'] === 0
                    && $counts['stale_incoming'] === 0
                    && $counts['orphan_directories'] === 0;
            });

        // Reported by nothing means deleted by nothing.
        foreach ($staleFiles as $path) {
            $this->assertFileExists($path);
        }
        $this->assertDirectoryExists($staleDirectory);
        $this->assertDirectoryExists($foreignOrphan);

        // The counts are handed to the page on the next load, so the page does
        // not have to pay for a fresh scan to show them.
        $this->actingAs($owner)->get(route('storage.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('storage/index')
                ->where('maintenance.stale_incoming', 0)
                ->where('maintenance.orphan_directories', 0)
                ->where('maintenance.cleaned', null)
                ->where('maintenance.kept', null));
    }

    /**
     * The platform pass flashes the same counts, with what it actually removed.
     */
    public function test_the_platform_prune_reports_what_it_cleaned(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);

        $staging = storage_path('app/private/staging/'.str_repeat('a', 26));
        $parked = storage_path('app/private/deployments/incoming/'.str_repeat('d', 26).'-site.zip');

        File::ensureDirectoryExists($staging);
        touch($staging, time() - (3 * 86400));

        File::ensureDirectoryExists(dirname($parked));
        file_put_contents($parked, 'zip');
        touch($parked, time() - (3 * 86400));

        $this->actingAs($operator)->post(route('operator.storage.prune'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '2 berkas sementara dibersihkan'))
            ->assertSessionHas('maintenance', fn (array $counts): bool => $counts['cleaned'] === 2
                && $counts['kept'] === 0
                && $counts['stale_staging'] === 0
                && $counts['stale_incoming'] === 0);

        $this->assertDirectoryDoesNotExist($staging);
        $this->assertFileDoesNotExist($parked);
    }

    public function test_the_storage_page_starts_without_maintenance_counts(): void
    {
        $owner = User::factory()->create();

        // Nothing has been inspected yet, so the page is told so rather than
        // paying for a full scan on every load.
        $this->actingAs($owner)->get(route('storage.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('storage/index')
                ->where('maintenance', null));
    }

    /**
     * The page lists many projects, so its figures come from aggregates rather
     * than a full `retentionPlan()` per project. That optimisation must still
     * report the same count the full plan would — a page that always claims
     * "every revision is referenced" would silently mislead the owner.
     */
    public function test_the_storage_page_reports_unreferenced_revisions_from_aggregates(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = $this->makeProject($owner, 'Agregat', 'agregat');
        $deployments = app(SiteDeploymentService::class);

        // One orphaned revision, then the working copy: the orphan is the only
        // one the page should count.
        $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Dua</h1>'));

        $full = app(StorageMaintenanceService::class)->retentionPlan($project->refresh());

        $this->actingAs($owner)->get(route('storage.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('storage/index')
                ->where('projects.0.retention.unreferenced', $full['unreferenced'])
                ->where('projects.0.retention.reclaimable', $full['reclaimable'])
                ->where('projects.0.deployments', 2));
    }

    /**
     * Deletion is two-stage. A live project reaching the permanent-purge route
     * is a mistake, not a request to destroy it in one step.
     */
    public function test_a_live_project_cannot_be_permanently_purged(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hidup', 'hidup');
        $deployments = app(SiteDeploymentService::class);
        $deployment = $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Hidup</h1>'));
        $directory = $deployments->directory($project, $deployment);

        $this->actingAs($owner)
            ->post(route('storage.projects.purge', $project))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('projects', ['id' => $project->id]);
        $this->assertDirectoryExists($directory);

        // Trashed first, then purged: the documented path still works.
        $project->delete();

        $this->actingAs($owner)
            ->post(route('storage.projects.purge', $project))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
        $this->assertDirectoryDoesNotExist($directory);
    }

    /**
     * An operator deleting a tenant's project is the most consequential action
     * on the panel, and the class promises every action is recorded.
     */
    public function test_an_operator_purge_is_recorded_as_an_activity_event(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $owner = User::factory()->create();
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $project = $this->makeProject($owner, 'Bersih', 'bersih');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Bersih</h1>'));
        $project->delete();

        $this->actingAs($operator)->delete(route('operator.purge', $project))->assertRedirect();

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);

        // The foreign key nulls the project out with the row, so the entry has
        // to carry its own identity to stay readable.
        $event = DB::table('activity_events')->where('action', 'operator_purged')->first();
        $this->assertNotNull($event, 'The operator purge left no activity event.');
        $this->assertSame($operator->id, (int) $event->actor_id);
        $this->assertNull($event->project_id);

        $details = json_decode((string) $event->details, true);
        $this->assertSame($project->slug, $details['slug'] ?? null);
        $this->assertSame($project->name, $details['name'] ?? null);
    }

    public function test_an_operator_cannot_purge_a_live_project(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $owner = User::factory()->create();
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $project = $this->makeProject($owner, 'Tetap hidup', 'tetap-hidup');

        $this->actingAs($operator)
            ->delete(route('operator.purge', $project))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('projects', ['id' => $project->id]);
        $this->assertDatabaseMissing('activity_events', ['action' => 'operator_purged']);
    }

    /**
     * Account emails are stored the way the user typed them, so the operator
     * allowlist must not depend on case.
     */
    public function test_a_mixed_case_operator_email_can_operate(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $operator = User::factory()->create(['email' => 'OPERATOR@Example.Test']);

        $this->actingAs($operator)->get(route('operator.index'))->assertOk();

        $intruder = User::factory()->create(['email' => 'bukan-operator@example.test']);
        $this->actingAs($intruder)->get(route('operator.index'))->assertForbidden();
    }

    public function test_only_an_operator_can_change_an_account_plan(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $owner = User::factory()->create(['plan' => 'starter']);
        $operator = User::factory()->create(['email' => 'operator@example.test']);

        $this->actingAs($owner)
            ->patch(route('operator.accounts.plan', $owner), ['plan' => 'studio'])
            ->assertForbidden();

        $this->actingAs($operator)
            ->patch(route('operator.accounts.plan', $owner), ['plan' => 'studio'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('studio', $owner->fresh()->plan);
        $this->assertDatabaseHas('activity_events', [
            'actor_id' => $operator->id,
            'action' => 'account_plan_changed',
        ]);
    }

    public function test_operator_cannot_assign_an_unknown_account_plan(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $owner = User::factory()->create(['plan' => 'starter']);
        $operator = User::factory()->create(['email' => 'operator@example.test']);

        $this->actingAs($operator)
            ->patch(route('operator.accounts.plan', $owner), ['plan' => 'enterprise'])
            ->assertSessionHasErrors('plan');

        $this->assertSame('starter', $owner->fresh()->plan);
        $this->assertDatabaseMissing('activity_events', ['action' => 'account_plan_changed']);
    }

    public function test_operator_audit_filters_by_action_and_redacts_sensitive_details(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        ActivityEvent::create([
            'project_id' => null,
            'actor_id' => $operator->id,
            'action' => 'api_token_created',
            'details' => [
                'name' => 'CI',
                'token' => 'lnc_secret',
                'payload' => ['email' => 'owner@example.test', 'path' => 'private.txt'],
            ],
        ]);
        ActivityEvent::create([
            'project_id' => null,
            'actor_id' => $operator->id,
            'action' => 'account_plan_changed',
            'details' => ['from' => 'starter', 'to' => 'studio'],
        ]);

        $this->actingAs($operator)
            ->get(route('operator.index', ['audit_action' => 'api_token_created']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('audit.total', 1)
                ->where('audit.data.0.action', 'api_token_created')
                ->where('audit.data.0.details.token', '[REDACTED]')
                ->where('audit.data.0.details.payload.email', '[REDACTED]')
                ->where('audit.data.0.details.payload.path', '[REDACTED]'));
    }

    /**
     * Scoping the owner's view must not scope the operator panel: seeing every
     * tenant's leftovers is the whole point of that surface.
     */
    public function test_the_operator_panel_keeps_the_platform_wide_view(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);

        $owner = User::factory()->create();
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $project = $this->makeProject($owner, 'Yatim', 'yatim');
        $deployments = app(SiteDeploymentService::class);
        $deployment = $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Yatim</h1>'));

        $leftover = dirname($deployments->directory($project, $deployment))
            .DIRECTORY_SEPARATOR.str_repeat('a', 26);
        File::ensureDirectoryExists($leftover);

        $this->actingAs($operator)->get(route('operator.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('operator/index')
                ->has('storage.orphan_directories', 1));
    }

    /**
     * The report is a table, so it is read as one flattened string: a row's
     * label and its status only mean something together, and the wrapping the
     * table does inserts whitespace the assertions must not depend on.
     */
    private function doctorOutput(): string
    {
        return (string) preg_replace('/\s+/', ' ', Artisan::output());
    }

    public function test_the_doctor_reports_a_disabled_email_verification_requirement(): void
    {
        config(['luncur.require_email_verification' => false]);

        Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertMatchesRegularExpression('/Wajib verifikasi email\s*\|\s*PERHATIAN/', $output);
        $this->assertStringContainsString('tanpa alamat terverifikasi', $output);

        // Enabled, the same check is satisfied and says so.
        config(['luncur.require_email_verification' => true]);

        Artisan::call('luncur:doctor');

        $this->assertMatchesRegularExpression('/Wajib verifikasi email\s*\|\s*OK/', $this->doctorOutput());
    }

    /**
     * A deployment whose files are missing from disk is data loss, and it used
     * to be reported as a consistent store.
     */
    public function test_the_doctor_reports_incomplete_deployment_directories(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Hilang', 'hilang');
        $deployments = app(SiteDeploymentService::class);
        $deployment = $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Ada</h1>'));

        File::delete($deployments->directory($project, $deployment).DIRECTORY_SEPARATOR.'index.html');

        Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertMatchesRegularExpression('/Konsistensi berkas\s*\|\s*GAGAL/', $output);
        $this->assertStringContainsString('1 direktori tidak lengkap', $output);
    }

    public function test_the_doctor_reports_pending_migrations(): void
    {
        DB::table('migrations')->orderByDesc('id')->limit(1)->delete();

        Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertMatchesRegularExpression('/Basis data\s*\|\s*PERHATIAN/', $output);
        $this->assertStringContainsString('migrasi tertunda', $output);
    }

    /**
     * An enabled queue with nothing waiting is healthy. Warning about it either
     * way trains the operator to ignore the row that matters.
     */
    public function test_the_doctor_accepts_an_enabled_queue_with_nothing_waiting(): void
    {
        config([
            'luncur.queue_deployments' => true,
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => ProcessDeploymentJob::TIMEOUT_SECONDS + 1,
        ]);

        Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertMatchesRegularExpression('/Antrean deployment\s*\|\s*OK/', $output);
        $this->assertStringNotContainsString('queue:work', $output);

        // With work waiting, the warning is earned.
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);

        Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertMatchesRegularExpression('/Antrean deployment\s*\|\s*PERHATIAN/', $output);
        $this->assertStringContainsString('queue:work', $output);
    }

    /**
     * A revision stuck in `processing` with a stale heartbeat is the case the
     * reaper exists for. The doctor must show it before the reaper sweeps it,
     * because the age is what tells an operator whether a worker is wedged.
     */
    public function test_the_doctor_reports_a_stalled_processing_revision(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Tertahan', 'tertahan');

        Deployment::factory()->forProject($project)->processing()->create([
            'heartbeat_at' => now()->subSeconds(ProcessDeploymentJob::STALE_AFTER_SECONDS + 60),
            'created_at' => now()->subSeconds(ProcessDeploymentJob::STALE_AFTER_SECONDS + 120),
        ]);

        Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertMatchesRegularExpression('/Kesehatan antrean\s*\|\s*PERHATIAN/', $output);
        $this->assertStringContainsString('tanpa heartbeat segar', $output);

        // A fresh heartbeat is a busy worker, not a wedged one.
        Deployment::query()->update(['heartbeat_at' => now(), 'created_at' => now()]);

        Artisan::call('luncur:doctor');

        $this->assertMatchesRegularExpression('/Kesehatan antrean\s*\|\s*OK/', $this->doctorOutput());
    }

    /**
     * Failed revisions are reported even with the queue disabled: the
     * in-request path fails the same way, and a silent failure count is how a
     * broken upload goes unnoticed.
     */
    public function test_the_doctor_reports_failed_revisions_without_a_queue(): void
    {
        config(['luncur.queue_deployments' => false]);
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Gagal', 'gagal-doctor');

        Deployment::factory()->forProject($project)->failed()->create();

        Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertMatchesRegularExpression('/Kesehatan antrean\s*\|\s*OK/', $output);
        $this->assertStringContainsString('1 revisi gagal', $output);
    }

    public function test_the_doctor_fails_when_queue_retry_can_duplicate_a_long_job(): void
    {
        config([
            'luncur.queue_deployments' => true,
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => ProcessDeploymentJob::TIMEOUT_SECONDS,
        ]);

        $exit = Artisan::call('luncur:doctor');
        $output = $this->doctorOutput();

        $this->assertSame(1, $exit);
        $this->assertMatchesRegularExpression('/Waktu ulang antrean\s*\|\s*GAGAL/', $output);
        $this->assertStringContainsString('dapat diproses ganda', $output);
    }

    /**
     * A mistyped retention override must not be read as "everything expired".
     */
    public function test_purge_trash_refuses_an_unusable_days_override(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Sampah', 'sampah');
        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Sampah</h1>'));
        $project->delete();

        foreach (['', 'abc', '0', '-3', '7hari'] as $unusable) {
            $exit = $this->artisan('luncur:purge-trash', ['--days' => $unusable])->run();

            // Nothing is deleted first, and the refusal is reported as a
            // failure so a scheduler surfaces it.
            $this->assertDatabaseHas('projects', ['id' => $project->id]);
            $this->assertSame(1, $exit);
        }

        // A real number still works, and a recent trash entry is still kept.
        $this->artisan('luncur:purge-trash', ['--days' => '1'])->assertSuccessful();
        $this->assertDatabaseHas('projects', ['id' => $project->id]);
    }

    /**
     * A project directory whose row is gone is leftover storage: nothing else
     * reports it, and it used to be invisible to both the report and the pass.
     */
    public function test_a_project_directory_without_a_row_is_reported_and_reclaimed(): void
    {
        $owner = User::factory()->create();
        $deployments = app(SiteDeploymentService::class);
        $live = $this->makeProject($owner, 'Hidup', 'hidup');
        $liveDeployment = $deployments->deployUpload($live, $owner, $this->htmlUpload('<h1>Hidup</h1>'));

        // An emptied project directory: no row, and no subdirectories at all.
        $empty = storage_path('app/private/sites/'.str_repeat('e', 26));
        File::ensureDirectoryExists($empty);
        touch($empty, time() - 7200);

        // A project directory whose row and revisions are both gone.
        $dead = $this->makeProject($owner, 'Mati', 'mati');
        $deadDeployment = $deployments->deployUpload($dead, $owner, $this->htmlUpload('<h1>Mati</h1>'));
        $deadDirectory = dirname($deployments->directory($dead, $deadDeployment));
        DB::table('projects')->where('id', $dead->id)->delete();
        touch($deadDirectory, time() - 7200);

        $service = app(StorageMaintenanceService::class);
        $report = $service->inspect();

        $this->assertEqualsCanonicalizing(
            [$this->normalizePath($empty), $this->normalizePath($deadDirectory)],
            $this->normalizePaths($report['orphan_project_directories']),
        );
        $this->assertSame([], $report['orphan_directories']);

        // A project that still has a row — even a trashed one — is not leftover.
        $trashed = $this->makeProject($owner, 'Sampah', 'sampah');
        $trashedDeployment = $deployments->deployUpload($trashed, $owner, $this->htmlUpload('<h1>Sampah</h1>'));
        $trashedDirectory = dirname($deployments->directory($trashed, $trashedDeployment));
        $trashed->delete();

        $this->assertNotContains(
            $this->normalizePath($trashedDirectory),
            $this->normalizePaths($service->inspect()['orphan_project_directories']),
        );

        $service->prune(3600);

        $this->assertDirectoryDoesNotExist($empty);
        $this->assertDirectoryDoesNotExist($deadDirectory);
        $this->assertDirectoryExists($deployments->directory($live, $liveDeployment));
        $this->assertDirectoryExists($deployments->directory($trashed, $trashedDeployment));
    }

    /**
     * Backup archives are written to their own temporary area, and a request
     * that dies before the response is sent leaves one behind.
     */
    public function test_stale_backup_archives_are_reported_and_pruned(): void
    {
        $root = storage_path('app/private/backups');
        File::ensureDirectoryExists($root);

        $stale = $root.DIRECTORY_SEPARATOR.'project-backup-lama';
        $fresh = $root.DIRECTORY_SEPARATOR.'project-backup-baru';
        file_put_contents($stale, 'zip');
        file_put_contents($fresh, 'zip');
        touch($stale, time() - 7200);

        $service = app(StorageMaintenanceService::class);
        $reported = $this->normalizePaths($service->inspect()['stale_backups']);

        $this->assertContains($this->normalizePath($stale), $reported);
        $this->assertNotContains($this->normalizePath($fresh), $reported);

        $service->prune(3600);

        $this->assertFileDoesNotExist($stale);
        $this->assertFileExists($fresh);
    }

    /**
     * The plan reports what nothing references. It takes no "keep the newest N"
     * parameter, because every release deployment is already protected and no
     * route deletes a single immutable revision.
     */
    public function test_the_retention_plan_reports_only_unreferenced_revisions(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Retensi', 'retensi');
        $deployments = app(SiteDeploymentService::class);

        $orphan = $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        $working = $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Dua</h1>'));

        $plan = app(StorageMaintenanceService::class)->retentionPlan($project->refresh());

        $this->assertSame([$orphan->id], array_column($plan['candidates'], 'id'));
        $this->assertSame((int) $orphan->total_size, $plan['reclaimable']);
        $this->assertSame(1, $plan['protected']);
        $this->assertSame($working->id, $project->working_deployment_id);
    }

    /**
     * The quota charges every immutable revision, so the trash page has to
     * report all of them: reporting only the working copy understates what
     * emptying the trash frees.
     */
    public function test_the_trash_page_sums_every_revision(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Jumlah', 'jumlah');
        $deployments = app(SiteDeploymentService::class);
        $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));
        $deployments->deployUpload($project, $owner, $this->htmlUpload('<h1>Dua yang jauh lebih panjang</h1>'));

        $expectedFiles = (int) $project->deployments()->sum('file_count');
        $expectedBytes = (int) $project->deployments()->sum('total_size');
        $workingBytes = (int) $project->workingDeployment->total_size;

        $this->assertGreaterThan(
            $workingBytes,
            $expectedBytes,
            'The two revisions must differ in size for this test to mean anything.',
        );

        $project->delete();

        $this->actingAs($owner)->get(route('trash.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('trash/index')
                ->has('projects.data', 1)
                ->where('projects.data.0.fileCount', $expectedFiles)
                ->where('projects.data.0.totalSize', $expectedBytes));
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function normalizePaths(array $paths): array
    {
        return array_map(fn (string $path): string => $this->normalizePath($path), $paths);
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
