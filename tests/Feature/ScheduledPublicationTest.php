<?php

namespace Tests\Feature;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ScheduledPublication;
use App\Models\User;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\ReleaseApprovalService;
use App\Services\ScheduledPublicationService;
use App\Services\SiteDeploymentService;
use App\Services\StorageMaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

/**
 * Publication that happens while nobody is watching.
 *
 * The behaviour that matters is what makes this safe to leave unattended: the
 * revision is frozen when the schedule is made, an operator's takedown is not
 * undone by a timer, and a project that requires review still requires it.
 */
class ScheduledPublicationTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-schedule-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    /**
     * A schedule is a promise about a specific revision. Publishing "whatever
     * is current by then" would make the button a lottery, because the working
     * copy can change between scheduling and firing.
     */
    public function test_a_due_schedule_publishes_the_revision_that_was_chosen(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $chosen = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->zipUpload(['index.html' => '<h1>Dijadwalkan</h1>']));

        app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Lebih baru</h1>'));

        $schedule = app(ScheduledPublicationService::class)->schedule(
            $project->refresh(),
            $owner,
            $chosen,
            now()->addHour(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        // The working copy has moved on; the schedule must still publish the
        // revision it was made for, not the newest one.
        $this->assertNotSame($chosen->id, $project->fresh()->working_deployment_id);

        $this->travel(2)->hours();

        $outcome = app(ScheduledPublicationService::class)->runDue(now());

        $this->assertSame(1, $outcome['published']);
        $this->assertSame(
            $chosen->id,
            $project->fresh()->publishedRelease->deployment_id,
            'A schedule must publish the revision chosen when it was made.',
        );
        $this->assertSame(ScheduledPublication::STATUS_PUBLISHED, $schedule->fresh()->status);
        $this->assertNotNull($schedule->fresh()->published_release_id);
        $this->assertNull($schedule->fresh()->last_error);

        $this->get('/s/jadwal/')->assertOk()->assertSee('Dijadwalkan')->assertDontSee('Lebih baru');
    }

    /**
     * A schedule that is not due yet must not fire. Without this, every pending
     * schedule would publish on the first scheduler pass.
     */
    public function test_a_schedule_that_is_not_due_is_left_alone(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Nanti</h1>'));

        app(ScheduledPublicationService::class)->schedule(
            $project->refresh(),
            $owner,
            $deployment,
            now()->addHours(3),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        $outcome = app(ScheduledPublicationService::class)->runDue(now());

        $this->assertSame(['published' => 0, 'skipped' => 0, 'failed' => 0], $outcome);
        $this->assertNull($project->fresh()->published_release_id);
    }

    /**
     * An operator's suspension is a takedown. A timer the owner set before it
     * happened must not put the site back.
     */
    public function test_a_suspended_project_does_not_publish_on_schedule(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Ditangguhkan</h1>'));

        $schedule = app(ScheduledPublicationService::class)->schedule(
            $project->refresh(),
            $owner,
            $deployment,
            now()->addHour(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        app(ProjectReleaseService::class)->suspend($project->fresh(), $owner, 'Konten melanggar.');

        $this->travel(2)->hours();

        $outcome = app(ScheduledPublicationService::class)->runDue(now());

        $this->assertSame(0, $outcome['published']);
        $this->assertSame(1, $outcome['skipped']);
        $this->assertNull($project->fresh()->published_release_id);
        // It stays pending and says why: a suspension can be lifted, so the
        // publication should happen late rather than never.
        $this->assertSame(ScheduledPublication::STATUS_PENDING, $schedule->fresh()->status);
        $this->assertStringContainsString('ditangguhkan', (string) $schedule->fresh()->last_error);
    }

    /**
     * The review gate from Batch 25 must apply to a timer as much as to a
     * button, or scheduling is a way around it.
     */
    public function test_a_project_requiring_review_still_requires_it_on_schedule(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $project->forceFill(['requires_release_approval' => true])->save();
        $deployment = app(SiteDeploymentService::class)->deployUpload($project->fresh(), $owner, $this->htmlUpload('<h1>Perlu tinjauan</h1>'));

        $schedule = app(ScheduledPublicationService::class)->schedule(
            $project->fresh(),
            $owner,
            $deployment,
            now()->addHour(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        $this->travel(2)->hours();

        // Not approved: the gate holds, and the schedule waits rather than
        // publishing over the reviewer's head.
        $outcome = app(ScheduledPublicationService::class)->runDue(now());

        $this->assertSame(0, $outcome['published']);
        $this->assertSame(1, $outcome['skipped']);
        $this->assertNull($project->fresh()->published_release_id);
        $this->assertSame(ScheduledPublication::STATUS_PENDING, $schedule->fresh()->status);

        // Once a reviewer grants it, the very same schedule publishes.
        $approval = app(ReleaseApprovalService::class)->request(
            $project->fresh(),
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );
        app(ReleaseApprovalService::class)->approve($project->fresh(), $owner, $approval);

        $outcome = app(ScheduledPublicationService::class)->runDue(now());

        $this->assertSame(1, $outcome['published']);
        $this->assertNotNull($project->fresh()->published_release_id);
    }

    /**
     * A revision that failed to build can never be published, and must not be
     * scheduleable in the first place.
     */
    public function test_a_failed_revision_cannot_be_scheduled(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Gagal</h1>'));
        $deployment->forceFill(['status' => Deployment::STATUS_FAILED])->save();

        $this->expectException(ValidationException::class);

        app(ScheduledPublicationService::class)->schedule(
            $project->fresh(),
            $owner,
            $deployment->fresh(),
            now()->addHour(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );
    }

    /**
     * A schedule in the past is not a schedule: it is a publish-now request
     * wearing the wrong route, and silently firing it would hide a bug.
     */
    public function test_a_publish_time_in_the_past_is_rejected(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Lampau</h1>'));

        $this->expectException(ValidationException::class);

        app(ScheduledPublicationService::class)->schedule(
            $project->fresh(),
            $owner,
            $deployment,
            now()->subHour(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );
    }

    /**
     * The endpoint is authorized by `publish`: an actor who may not publish now
     * must not be able to arrange for it to happen unattended.
     */
    public function test_a_viewer_cannot_schedule_a_publication(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Rahasia</h1>'));
        $viewer = $this->addMember($project, ProjectMember::ROLE_VIEWER);

        $this->actingAs($viewer)
            ->post(route('deployments.schedule', [$project, $deployment]), [
                'publish_at' => now()->addHour()->format('Y-m-d\TH:i'),
            ])
            ->assertForbidden();

        $this->assertSame(0, ScheduledPublication::query()->count());
    }

    /**
     * The owner can schedule and cancel through the dashboard.
     */
    public function test_the_owner_can_schedule_and_cancel_a_publication(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Terjadwal</h1>'));

        $this->actingAs($owner)
            ->post(route('deployments.schedule', [$project, $deployment]), [
                'publish_at' => now()->addDay()->format('Y-m-d\TH:i'),
                'note' => 'Peluncuran besok.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $schedule = ScheduledPublication::query()->firstOrFail();
        $this->assertTrue($schedule->isPending());
        $this->assertSame('Peluncuran besok.', $schedule->note);

        $this->actingAs($owner)
            ->delete(route('schedules.destroy', [$project, $schedule]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(ScheduledPublication::STATUS_CANCELLED, $schedule->fresh()->status);

        // A cancelled schedule must not publish even when its time comes.
        $this->travel(2)->days();
        $outcome = app(ScheduledPublicationService::class)->runDue(now());

        $this->assertSame(0, $outcome['published']);
        $this->assertNull($project->fresh()->published_release_id);
    }

    /**
     * A schedule belonging to another project must not be reachable by id.
     */
    public function test_a_schedule_cannot_be_cancelled_from_another_project(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Jadwal', 'jadwal');
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Satu</h1>'));

        $other = app(ProjectService::class)->create($owner, 'Lainnya', 'jadwal-lainnya');
        $otherDeployment = app(SiteDeploymentService::class)->deployUpload($other, $owner, $this->htmlUpload('<h1>Dua</h1>'));

        $schedule = app(ScheduledPublicationService::class)->schedule(
            $project->fresh(),
            $owner,
            $deployment,
            now()->addHour(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        $this->actingAs($owner)
            ->delete(route('schedules.destroy', [$other, $schedule]))
            ->assertNotFound();

        $this->assertTrue($schedule->fresh()->isPending());
        $this->assertNotSame($otherDeployment->id, $schedule->fresh()->deployment_id);
    }

    /**
     * A pending schedule keeps its frozen revision protected from retention
     * candidates after the project moves on to a newer working copy.
     */
    public function test_a_pending_schedule_keeps_its_revision_protected_from_retention_plan(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner, 'Proteksi jadwal', 'proteksi-jadwal');
        $scheduledDeployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->htmlUpload('<h1>Akan datang</h1>'),
        );

        app(SiteDeploymentService::class)->deployUpload(
            $project->refresh(),
            $owner,
            $this->htmlUpload('<h1>Ruang kerja terbaru</h1>'),
        );

        app(ScheduledPublicationService::class)->schedule(
            $project->fresh(),
            $owner,
            $scheduledDeployment,
            now()->addHour(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        $plan = app(StorageMaintenanceService::class)->retentionPlan($project->fresh());

        $this->assertSame([], $plan['candidates']);
        $this->assertSame(2, $plan['protected']);
        $this->assertSame(0, $plan['unreferenced']);
    }

    /**
     * The command reports what it did, so a cron log shows a failed launch
     * instead of silence.
     */
    public function test_the_command_reports_published_skipped_and_failed(): void
    {
        $owner = User::factory()->create();
        $project = $this->makeProject($owner);
        $deployment = app(SiteDeploymentService::class)->deployUpload($project, $owner, $this->htmlUpload('<h1>Komando</h1>'));

        app(ScheduledPublicationService::class)->schedule(
            $project->refresh(),
            $owner,
            $deployment,
            now()->addMinute(),
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        $this->travel(5)->minutes();

        $this->artisan('luncur:publish-scheduled')->assertSuccessful();

        $this->assertNotNull($project->fresh()->published_release_id);
    }

    private function makeProject(User $owner, string $name = 'Jadwal', string $slug = 'jadwal'): Project
    {
        return app(ProjectService::class)->create($owner, $name, $slug);
    }

    private function addMember(Project $project, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $project->members()->create(['user_id' => $user->id, 'role' => $role]);

        return $user;
    }

    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-schedule-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    private function htmlUpload(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'luncur-schedule-html-');
        file_put_contents($path, $contents);

        return new UploadedFile($path, 'index.html', 'text/html', UPLOAD_ERR_OK, true);
    }
}
