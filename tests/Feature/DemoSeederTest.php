<?php

namespace Tests\Feature;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\ReleaseApproval;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-demo-tests-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($this->testStoragePath);
        $this->app->useStoragePath($this->testStoragePath);
        config(['luncur.content_disk' => 'local', 'inertia.ssr.enabled' => false]);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStoragePath);

        parent::tearDown();
    }

    public function test_demo_seeder_refuses_production_without_creating_users(): void
    {
        $this->app->instance('env', 'production');

        try {
            $this->artisan('db:seed', ['--class' => DemoSeeder::class, '--force' => true, '--no-interaction' => true])->run();
            $this->fail('A known demo login must never be created in production.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('projects', 0);
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_demo_seeder_refuses_nonempty_database_without_mutating_existing_account_or_project(): void
    {
        $user = User::factory()->create(['name' => 'Existing account', 'password' => Hash::make('unchanged')]);
        $project = Project::factory()->for($user)->create(['name' => 'Existing project']);
        $deployment = Deployment::factory()->for($project)->create(['status' => Deployment::STATUS_READY]);
        $project->update(['working_deployment_id' => $deployment->id]);
        $before = [$user->name, $user->password, $project->name, $project->working_deployment_id];

        try {
            $this->seed(DemoSeeder::class);
            $this->fail('Seeding must refuse to overwrite an existing installation.');
        } catch (RuntimeException) {
            $this->assertDatabaseMissing('users', ['email' => DemoSeeder::OWNER_EMAIL]);
        }

        $this->assertSame($before, [
            $user->fresh()->name,
            $user->fresh()->password,
            $project->fresh()->name,
            $project->fresh()->working_deployment_id,
        ]);
    }

    public function test_demo_workflow_has_ready_files_separate_public_and_draft_pointers_and_serves_initial_public_revision(): void
    {
        $this->seed(DemoSeeder::class);

        $project = Project::where('slug', 'demo-ruang-reka')->firstOrFail();
        $published = $project->publishedRelease->deployment;
        $draft = $project->workingDeployment;

        $this->assertNotSame($published->id, $draft->id);
        $this->assertTrue($published->isReady());
        $this->assertTrue($draft->isReady());

        $this->get('/s/demo-ruang-reka/')
            ->assertOk()
            ->assertSee('Pendaftaran segera dibuka')
            ->assertDontSee('Pendaftaran dibuka');
        $this->get('/s/demo-draft/')->assertNotFound();
        $this->get('/s/demo-ruang-reka/styles.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=UTF-8');
        $this->get('/s/demo-ruang-reka/tidak/ada')
            ->assertNotFound()->assertSee('Halaman ini belum dibuat.');

        $this->actingAs($project->user)
            ->post(route('deployments.publish', [$project, $draft]), ['base_version' => $project->lock_version])
            ->assertSessionHasNoErrors();
        $this->get('/s/demo-ruang-reka/')
            ->assertOk()->assertSee('Pendaftaran dibuka')->assertDontSee('Pendaftaran segera dibuka');
    }

    public function test_editor_is_blocked_until_owner_approves_and_viewer_cannot_edit_or_publish(): void
    {
        $this->seed(DemoSeeder::class);

        $project = Project::where('slug', 'demo-tinjauan')->firstOrFail();
        $editor = User::where('email', 'editor@demo.luncur.test')->firstOrFail();
        $viewer = User::where('email', 'viewer@demo.luncur.test')->firstOrFail();
        $owner = $project->user;
        $draft = $project->workingDeployment;

        $this->actingAs($editor)->post(route('deployments.publish', [$project, $draft]))
            ->assertRedirect()->assertSessionHasErrors('approval');
        $this->assertNull($project->fresh()->published_release_id);

        $this->actingAs($viewer)->patch(route('projects.update', $project), ['name' => 'Not allowed'])
            ->assertForbidden();
        $this->actingAs($viewer)->post(route('deployments.publish', [$project, $draft]))
            ->assertForbidden();

        $approval = ReleaseApproval::where('project_id', $project->id)->where('status', 'pending')->firstOrFail();
        $this->actingAs($owner)->post(route('releases.approval.approve', [$project, $approval]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($editor)->post(route('deployments.publish', [$project, $draft]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($project->fresh()->published_release_id);
    }
}
