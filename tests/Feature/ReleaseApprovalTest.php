<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ReleaseApproval;
use App\Models\User;
use App\Services\ProjectAccessService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\ReleaseApprovalService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

/**
 * The review gate in front of publication.
 *
 * The behaviour that matters most is the boundary: a project that never turned
 * the gate on must be unaffected, and a project that did must not be publishable
 * through any other door — dashboard, API, or reconfigure.
 */
class ReleaseApprovalTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-approval-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        config([
            'luncur.content_disk' => 'local',
            'filesystems.disks.local.root' => storage_path('app/private'),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);
        parent::tearDown();
    }

    /**
     * The gate is opt-in. Every project that exists today publishes as it
     * always has, which is what makes shipping this safe.
     */
    public function test_a_project_without_the_gate_publishes_as_before(): void
    {
        [$owner, $project, $deployment] = $this->makeProject();

        $this->assertFalse((bool) $project->fresh()->requires_release_approval);

        $this->actingAs($owner)
            ->post(route('deployments.publish', [$project, $deployment]), [
                'base_version' => $project->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($project->fresh()->published_release_id);
    }

    public function test_changing_the_review_gate_advances_the_project_version_and_is_audited(): void
    {
        [$owner, $project] = $this->makeProject();
        $version = $project->lock_version;

        $this->actingAs($owner)
            ->patch(route('projects.update', $project), [
                'base_version' => $version,
                'requires_release_approval' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) $project->fresh()->requires_release_approval);
        $this->assertSame($version + 1, $project->fresh()->lock_version);
        $this->assertDatabaseHas('activity_events', [
            'project_id' => $project->id,
            'action' => 'release_approval_gate_changed',
        ]);
    }

    /**
     * An editor who can publish cannot approve their own request, or the gate
     * is a formality.
     */
    public function test_an_editor_must_wait_for_approval_when_the_gate_is_on(): void
    {
        [, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);
        $editor = $this->addMember($project, ProjectMember::ROLE_EDITOR);

        $this->actingAs($editor)
            ->post(route('deployments.publish', [$project, $deployment]), [
                'base_version' => $project->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('approval');

        $this->assertNull($project->fresh()->published_release_id);
    }

    /**
     * The happy path: request, approve, then publish.
     */
    public function test_an_approved_revision_can_be_published(): void
    {
        [$owner, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);
        $editor = $this->addMember($project, ProjectMember::ROLE_EDITOR);

        $this->actingAs($editor)
            ->post(route('releases.approval.request', [$project, $deployment]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $approval = ReleaseApproval::query()->firstOrFail();
        $this->assertTrue($approval->isPending());

        $this->actingAs($owner)
            ->post(route('releases.approval.approve', [$project, $approval]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue($approval->fresh()->isApproved());

        $this->actingAs($editor)
            ->post(route('deployments.publish', [$project, $deployment]), [
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($project->fresh()->published_release_id);
    }

    /**
     * An approval is bound to the serving configuration as well as the
     * revision: approving a static publish does not authorise publishing that
     * same revision with different routing.
     */
    public function test_changing_the_serving_configuration_invalidates_the_approval(): void
    {
        [$owner, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);

        $approval = app(ReleaseApprovalService::class)->request(
            $project,
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );
        app(ReleaseApprovalService::class)->approve($project, $owner, $approval);

        $this->assertNotNull(app(ReleaseApprovalService::class)->validApprovalFor(
            $project,
            $deployment,
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        ));

        $this->assertNull(app(ReleaseApprovalService::class)->validApprovalFor(
            $project,
            $deployment,
            ['routing' => 'spa', 'not_found' => null, 'redirects' => []],
        ));
    }

    /**
     * Deciding is owner/admin only. An editor must not be able to approve,
     * which is the difference between a review and a rubber stamp.
     */
    public function test_an_editor_cannot_approve_a_request(): void
    {
        [, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);
        $editor = $this->addMember($project, ProjectMember::ROLE_EDITOR);

        $approval = app(ReleaseApprovalService::class)->request(
            $project,
            $editor,
            $deployment,
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        $this->actingAs($editor)
            ->post(route('releases.approval.approve', [$project, $approval]))
            ->assertForbidden();

        $this->assertTrue($approval->fresh()->isPending());
    }

    /**
     * An approval granted for one project must not be usable on another, even
     * if the caller supplies the ids by hand.
     */
    public function test_an_approval_cannot_be_used_across_projects(): void
    {
        [$owner, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);
        [$otherOwner, $otherProject] = $this->makeProject(
            ['requires_release_approval' => true],
            'Lain',
            'lain',
        );

        $approval = app(ReleaseApprovalService::class)->request(
            $project,
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );
        app(ReleaseApprovalService::class)->approve($project, $owner, $approval);

        $this->actingAs($otherOwner)
            ->post(route('releases.approval.approve', [$otherProject, $approval]))
            ->assertNotFound();
    }

    /**
     * The CI API is a different door to the same publication. A token with the
     * `publish` scope must not be able to walk past a review the dashboard
     * enforces, or the gate is trivially bypassed by not using the UI.
     */
    public function test_the_ci_api_cannot_bypass_the_gate(): void
    {
        [$owner, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);
        $token = app(ProjectAccessService::class)->createToken(
            user: $owner,
            project: $project,
            name: 'CI',
            scopes: [ApiToken::SCOPE_DEPLOY, ApiToken::SCOPE_PUBLISH],
            ttlDays: null,
        )['plaintext'];

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/projects/'.$project->id.'/publish', [
                'deployment_id' => $deployment->id,
            ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('approval', $response->json('errors', []));
        $this->assertNull($project->fresh()->published_release_id);
    }

    /**
     * Reconfiguring a live site also republishes, so it is subject to the same
     * review as any other publication.
     */
    public function test_reconfiguring_a_published_site_is_also_gated(): void
    {
        [$owner, $project, $deployment] = $this->makeProject();

        app(ProjectReleaseService::class)->publish(
            $project,
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null],
            $project->lock_version,
        );

        $project->fresh()->forceFill(['requires_release_approval' => true])->save();

        $this->actingAs($owner)
            ->post(route('projects.configuration', $project), [
                'routing' => 'spa',
                'base_version' => $project->fresh()->lock_version,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('approval');
    }

    /**
     * A decision cannot be revisited: a second reviewer acting on a stale row
     * must lose, not silently overwrite the first decision.
     */
    public function test_a_request_cannot_be_decided_twice(): void
    {
        [$owner, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);

        $approval = app(ReleaseApprovalService::class)->request(
            $project,
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );
        app(ReleaseApprovalService::class)->approve($project, $owner, $approval);

        $this->expectException(ValidationException::class);
        app(ReleaseApprovalService::class)->reject($project, $owner, $approval, 'Terlambat.');
    }

    /**
     * Rejection carries a reason the requester can act on.
     */
    public function test_a_rejection_records_its_reason(): void
    {
        [$owner, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);

        $approval = app(ReleaseApprovalService::class)->request(
            $project,
            $owner,
            $deployment,
            ['routing' => 'static', 'not_found' => null, 'redirects' => []],
        );

        $this->actingAs($owner)
            ->post(route('releases.approval.reject', [$project, $approval]), [
                'rejection_reason' => 'Halaman 404 belum ada.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('Halaman 404 belum ada.', $approval->fresh()->rejection_reason);
    }

    /**
     * A failed revision can never be published, and must not even be requestable.
     */
    public function test_a_failed_revision_cannot_be_requested(): void
    {
        [$owner, $project, $deployment] = $this->makeProject(['requires_release_approval' => true]);
        $deployment->forceFill(['status' => Deployment::STATUS_FAILED])->save();

        $this->actingAs($owner)
            ->post(route('releases.approval.request', [$project, $deployment->fresh()]))
            ->assertRedirect()
            ->assertSessionHasErrors('deployment_id');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: Project, 2: Deployment}
     */
    private function makeProject(array $attributes = [], string $name = 'Tinjau', string $slug = 'tinjau'): array
    {
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, $name, $slug);

        if ($attributes !== []) {
            $project->forceFill($attributes)->save();
        }

        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload(['index.html' => '<h1>Tinjau</h1>']),
        );

        return [$owner, $project->fresh(), $deployment];
    }

    private function addMember(Project $project, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $project->members()->create(['user_id' => $user->id, 'role' => $role]);

        return $user;
    }

    /** @param array<string, string> $files */
    private function zipUpload(array $files): UploadedFile
    {
        $path = tempnam($this->testStoragePath, 'upload-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }
}
