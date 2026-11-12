<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Services\AccountPlanService;
use App\Services\ProjectAccessService;
use App\Services\ProjectMembershipService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\ProjectTrafficService;
use App\Services\SiteDeploymentService;
use App\Services\StorageQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class ProjectAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luncur-analytics-'.bin2hex(random_bytes(12));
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
        $path = tempnam(sys_get_temp_dir(), 'luncur-analytics-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return new UploadedFile($path, 'site.zip', 'application/zip', UPLOAD_ERR_OK, true);
    }

    /** @param list<array{from: string, to: string, status: int}> $redirects */
    private function publishedProject(User $owner, array $redirects = []): Project
    {
        $project = app(ProjectService::class)->create($owner, 'Analytics', 'analytics');
        $deployment = app(SiteDeploymentService::class)->deployUpload(
            $project,
            $owner,
            $this->zipUpload([
                'index.html' => '<h1>Home</h1><link rel="stylesheet" href="/style.css">',
                'about.html' => '<h1>About</h1>',
                'style.css' => 'body { color: blue; }',
            ]),
        );

        app(ProjectReleaseService::class)->publish(
            project: $project->refresh(),
            actor: $owner,
            deployment: $deployment,
            configuration: ['routing' => 'static', 'not_found' => null, 'redirects' => $redirects],
            expectedVersion: $project->lock_version,
        );

        return $project->refresh();
    }

    public function test_only_successful_public_documents_record_path_and_utc_day_counts(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner, [
            ['from' => '/old', 'to' => '/about.html', 'status' => 302],
        ]);
        $today = now('UTC')->toDateString();

        $this->get('/s/analytics/?campaign=summer')->assertOk()->assertSee('Home');
        $this->get('/s/analytics/about.html?campaign=summer')->assertOk()->assertSee('About');
        $this->get('/s/analytics/style.css')->assertOk();
        $this->get('/s/analytics/missing.html')->assertNotFound();
        $this->get('/s/analytics/old?campaign=summer')->assertRedirect('/s/analytics/about.html?campaign=summer');

        $rows = DB::table('project_traffic_days')->where('project_id', $project->id)->orderBy('path')->get();
        $this->assertSame([
            ['day' => $today, 'path' => '/', 'views' => 1],
            ['day' => $today, 'path' => '/about.html', 'views' => 1],
        ], $rows->map(fn ($row): array => [
            'day' => (string) $row->day,
            'path' => (string) $row->path,
            'views' => (int) $row->views,
        ])->all());
    }

    public function test_preview_share_and_revision_urls_do_not_enter_public_analytics(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $deployment = $project->publishedRelease->deployment;
        $share = app(ProjectAccessService::class)->share(
            $project,
            $owner,
            $deployment->id,
            'analytics test',
            null,
        );

        $preview = $this->actingAs($owner)->get(route('projects.preview', $project))->assertRedirect();
        $previewPath = parse_url($preview->headers->get('Location'), PHP_URL_PATH);
        $this->get($previewPath)->assertOk();
        $this->get('/sh/'.$share['token'].'/')->assertOk();
        $this->get('/v/'.$project->id.'/'.$deployment->id.'/')->assertOk();

        $this->assertSame(0, DB::table('project_traffic_days')->where('project_id', $project->id)->count());
    }

    public function test_public_analytics_bounds_distinct_paths_per_day(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $traffic = app(ProjectTrafficService::class);

        for ($index = 0; $index < ProjectTrafficService::MAX_PATHS_PER_DAY; $index++) {
            $traffic->recordPublicDocument($project, 'generated-'.$index);
        }

        $traffic->recordPublicDocument($project, 'generated-overflow-a');
        $traffic->recordPublicDocument($project, 'generated-overflow-b');

        $this->assertSame(
            ProjectTrafficService::MAX_PATHS_PER_DAY + 1,
            DB::table('project_traffic_days')->where('project_id', $project->id)->count(),
        );
        $this->assertDatabaseHas('project_traffic_days', [
            'project_id' => $project->id,
            'path' => ProjectTrafficService::OTHER_PATH,
            'views' => 2,
        ]);
    }

    public function test_owner_sees_zero_filled_thirty_day_summary_and_other_accounts_cannot_read_it(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $traffic = app(ProjectTrafficService::class);
        $today = now('UTC')->startOfDay();

        DB::table('project_traffic_days')->insert([
            ['project_id' => $project->id, 'day' => $today->toDateString(), 'path' => '/', 'views' => 4],
            ['project_id' => $project->id, 'day' => $today->toDateString(), 'path' => '/about.html', 'views' => 7],
            ['project_id' => $project->id, 'day' => $today->copy()->subDay()->toDateString(), 'path' => '/', 'views' => 2],
            ['project_id' => $project->id, 'day' => $today->copy()->subDays(30)->toDateString(), 'path' => '/old.html', 'views' => 90],
        ]);

        $this->assertSame([
            'days' => 30,
            'totalViews' => 13,
            'daily' => array_map(fn ($offset): array => [
                'date' => $today->copy()->subDays(29 - $offset)->toDateString(),
                'views' => match ($offset) {
                    28 => 2,
                    29 => 11,
                    default => 0,
                },
            ], range(0, 29)),
            'topPages' => [
                ['path' => '/about.html', 'views' => 7],
                ['path' => '/', 'views' => 6],
            ],
        ], $traffic->summary($project));

        $this->actingAs($owner)->get(route('projects.show', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('projects/show')
                ->where('analytics.totalViews', 13)
                ->where('analytics.topPages.0.path', '/about.html')
                ->has('analytics.daily', 30));

        $this->actingAs(User::factory()->create())->get(route('projects.show', $project))->assertForbidden();
    }

    public function test_compare_page_caps_the_revision_picker_but_keeps_the_selected_base(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = app(ProjectService::class)->create($owner, 'Picker cap', 'picker-cap');
        $service = app(SiteDeploymentService::class);

        $first = $service->deployUpload($project, $owner, $this->zipUpload(['index.html' => '<h1>One</h1>']));

        // Push well past the picker cap of 100 revisions.
        $latest = $first;
        for ($i = 0; $i < 105; $i++) {
            $latest = $service->deployUpload($project, $owner, $this->zipUpload(['index.html' => "<h1>Rev {$i}</h1>"]));
        }

        // Comparing the newest against a base that predates the window: the base
        // must still be offered, or the page cannot describe what it compared.
        $this->actingAs($owner)->get(route('deployments.compare', ['project' => $project, 'deployment' => $latest, 'base' => $first->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('projects/compare')
                ->where('baseId', $first->id)
                ->where('deployments', fn ($options): bool => count($options) === 101
                    && in_array($first->id, collect($options)->pluck('id')->all(), true)
                    && in_array($latest->id, collect($options)->pluck('id')->all(), true)));
    }

    public function test_range_csv_and_membership_permissions(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->publishedProject($owner);
        $now = now('UTC')->startOfDay();
        DB::table('project_traffic_days')->insert([
            ['project_id' => $project->id, 'day' => $now->toDateString(), 'path' => '/new', 'views' => 3],
            ['project_id' => $project->id, 'day' => $now->copy()->subDays(8)->toDateString(), 'path' => '/old', 'views' => 4],
        ]);

        $this->actingAs($owner)->get(route('projects.analytics.download', ['project' => $project, 'days' => 7]))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertStreamedContent("\xEF\xBB\xBF\"Tanggal UTC\",Path,Tampilan\n".$now->toDateString().",/new,3\n");

        $email = 'collaborator@example.test';
        $invitation = app(ProjectMembershipService::class)->invite($project, $owner, $email, 'viewer');
        $collaborator = User::factory()->create(['email' => $email]);
        app(ProjectMembershipService::class)->accept($collaborator, $invitation['token']);
        $this->actingAs($collaborator)->get(route('projects.show', $project))->assertOk();
        $this->actingAs($collaborator)->put(route('files.update', [$project, $project->workingDeployment->files->first()]), [
            'content' => 'forbidden', 'base_version' => $project->fresh()->lock_version,
        ])->assertForbidden();

        $editor = User::factory()->create(['email' => 'editor@example.test']);
        $editorInvite = app(ProjectMembershipService::class)->invite($project, $owner, $editor->email, 'editor');
        app(ProjectMembershipService::class)->accept($editor, $editorInvite['token']);
        $this->actingAs($editor)->post(route('deployments.publish', [$project, $project->working_deployment_id]), [
            'base_version' => $project->fresh()->lock_version,
        ])->assertSessionHasNoErrors();

        $newProjectOwner = User::factory()->create(['plan' => 'starter']);
        config(['luncur.plans.starter.projects' => 1]);
        app(ProjectService::class)->create($newProjectOwner, 'Tekanan satu', 'plan-satu');
        try {
            app(ProjectService::class)->create($newProjectOwner, 'Tekanan dua', 'plan-dua');
            $this->fail('Project cap must be enforced by the service, not only by UI.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }

        config(['luncur.plans.starter.projects' => 5]);
        $this->assertSame(5, app(AccountPlanService::class)->projectLimit(User::factory()->create(['plan' => 'starter'])));
        config(['luncur.account_storage_bytes' => 100]);
        $this->assertSame(100, app(StorageQuotaService::class)->limitFor(User::factory()->create(['plan' => 'legacy'])));
    }

    public function test_member_admin_cannot_invite_another_admin(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->publishedProject($owner);
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $invitation = app(ProjectMembershipService::class)->invite($project, $owner, $admin->email, 'admin');
        app(ProjectMembershipService::class)->accept($admin, $invitation['token']);

        $this->actingAs($admin)
            ->post(route('projects.members.invite', $project), [
                'email' => 'new-admin@example.test',
                'role' => 'admin',
            ])
            ->assertForbidden();
    }

    public function test_custom_domain_serves_verified_project_and_preserves_path(): void
    {
        $owner = User::factory()->create();
        $project = $this->publishedProject($owner);
        $domain = app(ProjectAccessService::class)->addDomain($project, $owner, 'www.analytics.example.test');
        app(ProjectAccessService::class)->verifyDomain(
            $project,
            $owner,
            $domain->id,
            [$domain->verificationRecord()['value']],
        );

        $this->get('http://www.analytics.example.test/about.html')->assertOk()->assertSee('About')
            ->assertHeader('Link', '<'.rtrim(config('app.url'), '/').'/s/analytics/about.html>; rel="canonical"');
        $this->assertDatabaseHas('project_traffic_days', ['project_id' => $project->id, 'path' => '/about.html', 'views' => 1]);
        $this->get('http://analytics.example.test/index.html')->assertNotFound();
    }
}
