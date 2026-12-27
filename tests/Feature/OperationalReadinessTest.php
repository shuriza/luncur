<?php

namespace Tests\Feature;

use App\Billing\CheckoutProviderManager;
use App\Billing\ManualCheckoutProvider;
use App\Jobs\ProcessDeploymentJob;
use App\Models\Deployment;
use App\Models\User;
use App\Services\ProjectBackupService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

/**
 * Operational readiness: the probes an operator wires to monitoring, and the
 * restore drill that proves a backup is actually usable.
 */
class OperationalReadinessTest extends TestCase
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
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);
        parent::tearDown();
    }

    /**
     * The probes are read by infrastructure, not users, so they must be
     * reachable without an account — and must not leak the reasons a check
     * failed, which can include exception messages and connection strings.
     */
    public function test_the_health_endpoints_are_public_and_report_labels_without_detail(): void
    {
        $response = $this->getJson('/healthz')->assertOk();

        $response->assertJsonStructure([
            'status',
            'checks' => ['database' => ['status', 'severity'], 'storage', 'queue', 'mail'],
        ]);

        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringNotContainsString($this->testStoragePath, $body);
        $this->assertStringNotContainsString('sqlite', $body);
    }

    /**
     * Readiness is a gate: `200` when every critical component is up, `503`
     * when one is not, so a load balancer stops sending traffic.
     */
    public function test_readiness_returns_503_when_a_critical_component_is_down(): void
    {
        $this->getJson('/readyz')
            ->assertOk()
            ->assertJsonPath('ready', true);

        // Point the private store at a path that is a file, not a directory.
        // Storage is a critical component, so the instance must be reported
        // unready. The disk is resolved and cached, so it has to be forgotten
        // before the new root is observed.
        $blocker = $this->testStoragePath.'/bukan-direktori';
        File::put($blocker, 'x');
        config(['filesystems.disks.local.root' => $blocker]);
        Storage::forgetDisk('local');

        $this->getJson('/readyz')
            ->assertStatus(503)
            ->assertJsonPath('ready', false);

        $this->getJson('/healthz')
            ->assertOk()
            ->assertJsonPath('status', 'down')
            ->assertJsonPath('checks.storage.status', 'down');
    }

    /**
     * An advisory problem — a log mailer, a queue backlog — must not take the
     * instance out of rotation, because the web tier still serves fine.
     */
    public function test_an_advisory_problem_degrades_but_does_not_block_readiness(): void
    {
        // The test environment uses the array mailer, which cannot deliver.
        config(['mail.default' => 'log']);

        $this->getJson('/readyz')
            ->assertOk()
            ->assertJsonPath('ready', true);

        $this->getJson('/healthz')
            ->assertOk()
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.mail.status', 'degraded')
            ->assertJsonPath('checks.mail.severity', 'advisory');
    }

    /**
     * A disk that is filling up is an operator problem, not an outage: it still
     * serves requests, so it must not pull the instance out of rotation. Only a
     * store that cannot be written at all can. Without this distinction a small
     * host — a CI runner, a modest VPS — reports itself unable to serve while
     * serving perfectly well.
     */
    public function test_low_disk_space_degrades_but_does_not_block_readiness(): void
    {
        config(['luncur.storage_free_floor_bytes' => PHP_INT_MAX]);

        $this->getJson('/readyz')
            ->assertOk()
            ->assertJsonPath('ready', true);

        $this->getJson('/healthz')
            ->assertOk()
            ->assertJsonPath('checks.storage.status', 'degraded')
            ->assertJsonPath('checks.storage.severity', 'critical');
    }

    /**
     * An empty provider setting means "no provider configured", not "a provider
     * class named the empty string". A fresh install copies `.env.example`,
     * where the key is present but blank, and must not 500 on the plans page.
     */
    public function test_an_empty_checkout_provider_falls_back_to_the_manual_provider(): void
    {
        config(['luncur.checkout_provider' => '']);

        $this->assertInstanceOf(
            ManualCheckoutProvider::class,
            app(CheckoutProviderManager::class)->driver(),
        );

        $this->actingAs(User::factory()->create())
            ->get('/settings/plans')
            ->assertOk();
    }

    /**
     * The restore drill: a project is backed up, imported into a fresh account
     * on a "clean" instance, and then published and served. A backup that
     * imports but cannot be served is not a backup.
     */
    public function test_a_backup_restores_into_a_servable_release(): void
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Drill', 'drill');
        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload([
                'index.html' => '<h1>Dipulihkan</h1>',
                'tentang.html' => '<h1>Tentang</h1>',
            ]),
        );
        app(ProjectReleaseService::class)->publish(
            $project->refresh(),
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null],
            $project->lock_version,
        );

        $archive = app(ProjectBackupService::class)->export($project->refresh(), $deployment);
        $this->assertFileExists($archive);

        // A different account, as a recovery on another machine would be.
        $operator = User::factory()->create();
        $restored = app(ProjectBackupService::class)->import(
            $operator,
            new UploadedFile($archive, 'drill.zip', 'application/zip', UPLOAD_ERR_OK, true),
        );

        $this->assertSame($operator->id, $restored->user_id);
        $this->assertNull($restored->published_release_id);

        // The imported draft is a normal working copy: publish it and the site
        // serves, which is the whole point of the drill.
        $working = $restored->workingDeployment;
        $this->assertInstanceOf(Deployment::class, $working);
        $this->assertSame(2, $working->file_count);

        app(ProjectReleaseService::class)->publish(
            $restored->refresh(),
            $operator,
            $working,
            ['routing' => 'static', 'not_found' => null],
            $restored->lock_version,
        );

        $this->get('/s/'.$restored->slug.'/')
            ->assertOk()
            ->assertSee('Dipulihkan');
        $this->get('/s/'.$restored->slug.'/tentang.html')
            ->assertOk()
            ->assertSee('Tentang');

        File::delete($archive);
    }

    /**
     * A worker restart must not turn one upload into two revisions. Re-running
     * the job for a deployment that already finished has to be a no-op.
     */
    public function test_rerunning_a_completed_job_does_not_duplicate_a_deployment(): void
    {
        config(['luncur.queue_deployments' => true, 'queue.default' => 'database']);
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Restart', 'restart');

        $this->actingAs($owner)
            ->post(route('deployments.store', $project), [
                'upload' => $this->zipUpload(['index.html' => '<h1>Sekali</h1>']),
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

        $service = app(SiteDeploymentService::class);
        $job->handle($service);
        $this->assertTrue($reserved->fresh()->isReady());

        // The worker is killed and the same message is delivered again.
        $job->handle($service);
        $job->handle($service);

        $this->assertSame(1, $project->deployments()->count());
    }

    /**
     * The doctor mirrors `/readyz`: critical components decide readiness, and a
     * degraded advisory component must not make the row fail.
     */
    public function test_the_doctor_reports_readiness_for_critical_components_only(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://luncur.test',
            'mail.default' => 'smtp',
            'mail.from.address' => 'halo@luncur.test',
            'session.secure' => true,
            'luncur.content_origin' => 'https://konten.luncur.test',
            'luncur.require_email_verification' => true,
            // A degraded advisory component: the mailer is fine, but the queue
            // is enabled while still on the sync driver.
            'luncur.queue_deployments' => true,
            'queue.default' => 'sync',
        ]);

        $exit = Artisan::call('luncur:doctor');
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Kesiapan (readyz)', $output);
        $this->assertStringContainsString('siap menerima trafik', $output);
    }

    /**
     * The operator panel shows the same verdict as `/readyz`, from the same
     * report. Its job is to be readable, not to be a second opinion: a
     * degraded advisory component must appear as needing attention while the
     * instance is still reported ready.
     */
    public function test_the_operator_panel_reports_the_same_readiness_as_the_probe(): void
    {
        config([
            'luncur.operator_emails' => ['operator@example.test'],
            // A degraded advisory component: the queue is enabled while the
            // driver is still sync.
            'luncur.queue_deployments' => true,
            'queue.default' => 'sync',
        ]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);

        $this->actingAs($operator)
            ->get(route('operator.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('operator/index')
                ->where('readiness.ready', true)
                ->where('readiness.status', 'degraded')
                ->where('readiness.checks.queue.severity', 'advisory')
                ->where('readiness.checks.queue.status', 'degraded')
                ->where('readiness.checks.database.severity', 'critical'))
            // The detail is safe to show an operator, but the storage path is
            // not: it is machine-local and would let a panel reader
            // reconstruct the layout of the host.
            ->assertDontSee($this->testStoragePath);
    }

    /**
     * A critical component that is actually down takes the instance out of
     * rotation, and the panel has to say so rather than showing a green row
     * that disagrees with the load balancer.
     */
    public function test_the_operator_panel_reports_a_critical_component_that_is_down_as_unready(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);

        $blocker = $this->testStoragePath.'/bukan-direktori';
        File::put($blocker, 'x');
        config(['filesystems.disks.local.root' => $blocker]);
        Storage::forgetDisk('local');

        $this->getJson('/readyz')
            ->assertStatus(503)
            ->assertJsonPath('ready', false);

        $this->actingAs($operator)
            ->get(route('operator.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('readiness.ready', false)
                ->where('readiness.checks.storage.status', 'down'));
    }

    /** @param array<string, string> $files */
    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-ops-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }
}
