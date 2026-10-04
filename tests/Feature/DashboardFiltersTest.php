<?php

namespace Tests\Feature;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The dashboard toolbar is applied server-side, so the query string is the
 * contract: search, status, sort, and page size must each change the payload
 * instead of being decoration.
 */
class DashboardFiltersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $query
     */
    private function assertDashboard(User $user, array $query, callable $assertions): void
    {
        $this->actingAs($user)
            ->get(route('dashboard', $query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $assertions($page));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function projectNames(User $user, array $query = []): array
    {
        /** @var array{props: array{projects: array{data: list<array{name: string}>}}} $page */
        $page = $this->actingAs($user)->get(route('dashboard', $query))->assertOk()->viewData('page');

        return array_column($page['props']['projects']['data'], 'name');
    }

    private function publish(Project $project): Release
    {
        $deployment = Deployment::factory()->forProject($project)->create();
        $release = Release::factory()->create(['project_id' => $project->id, 'deployment_id' => $deployment->id]);
        $project->forceFill(['published_release_id' => $release->id])->save();

        return $release;
    }

    public function test_the_search_filter_matches_name_and_slug(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'Katalog Kopi', 'slug' => 'katalog-kopi']);
        Project::factory()->for($user)->create(['name' => 'Toko Roti', 'slug' => 'toko-roti']);

        $this->assertSame(['Katalog Kopi'], $this->projectNames($user, ['q' => 'kopi']));
        $this->assertSame(['Toko Roti'], $this->projectNames($user, ['q' => 'toko-roti']));
        $this->assertSame([], $this->projectNames($user, ['q' => 'tidak-ada']));
    }

    public function test_the_status_filter_separates_published_draft_and_suspended_projects(): void
    {
        $user = User::factory()->create();
        $published = Project::factory()->for($user)->create(['name' => 'Terbit']);
        Project::factory()->for($user)->create(['name' => 'Draf']);
        Project::factory()->for($user)->suspended()->create(['name' => 'Ditangguhkan']);
        $this->publish($published);

        $this->assertSame(['Terbit'], $this->projectNames($user, ['status' => 'published']));
        $this->assertSame(['Draf'], $this->projectNames($user, ['status' => 'draft']));
        $this->assertSame(['Ditangguhkan'], $this->projectNames($user, ['status' => 'suspended']));
        $this->assertCount(3, $this->projectNames($user));
    }

    public function test_a_suspended_project_is_not_counted_as_published_or_as_a_draft(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->suspended()->create(['name' => 'Ditahan']);
        $this->publish($project);

        $this->assertSame([], $this->projectNames($user, ['status' => 'published']));
        $this->assertSame([], $this->projectNames($user, ['status' => 'draft']));
    }

    public function test_the_sort_parameter_changes_the_order(): void
    {
        $user = User::factory()->create();
        $zebra = Project::factory()->for($user)->create(['name' => 'Zebra', 'created_at' => now()->subDays(3)]);
        $alpha = Project::factory()->for($user)->create(['name' => 'Alpha', 'created_at' => now()]);
        Deployment::factory()->forProject($zebra)->count(2)->create();
        Deployment::factory()->forProject($alpha)->create();

        $this->assertSame(['Alpha', 'Zebra'], $this->projectNames($user, ['sort' => 'name']));
        $this->assertSame(['Alpha', 'Zebra'], $this->projectNames($user, ['sort' => 'created']));
        $this->assertSame(['Zebra', 'Alpha'], $this->projectNames($user, ['sort' => 'deployments']));
    }

    public function test_an_unknown_status_or_sort_falls_back_to_the_default(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'Satu']);

        $this->assertDashboard($user, ['status' => 'nonsense', 'sort' => 'nonsense'], function (Assert $page): void {
            $page->where('filters.status', 'all')->where('filters.sort', 'updated');
        });
    }

    public function test_the_page_size_is_bounded_to_the_allowed_values(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->count(3)->create();

        $this->assertDashboard($user, ['per_page' => 24], function (Assert $page): void {
            $page->where('filters.per_page', 24);
        });
        $this->assertDashboard($user, ['per_page' => 9999], function (Assert $page): void {
            $page->where('filters.per_page', 12);
        });
    }

    public function test_the_stats_count_only_the_accounts_own_projects_and_report_the_plan(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        Project::factory()->for($user)->count(2)->create();
        Project::factory()->for($user)->suspended()->create();
        Project::factory()->create();

        $this->assertDashboard($user, [], function (Assert $page): void {
            $page->where('stats.projects', 3)
                ->where('stats.trashed', 0)
                ->where('stats.plan', 'starter')
                ->where('stats.planLabel', 'Starter')
                ->where('stats.projectLimit', 5);
        });
    }

    public function test_a_member_sees_a_shared_project_but_stats_count_only_owned_projects(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $shared = Project::factory()->for($owner)->create(['name' => 'Bersama']);
        $shared->members()->create(['user_id' => $member->id, 'role' => 'editor']);

        $this->assertSame(['Bersama'], $this->projectNames($member));
        $this->assertDashboard($member, [], function (Assert $page): void {
            $page->where('stats.projects', 0);
        });
    }

    public function test_the_storage_total_counts_every_revision_of_owned_projects(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        Deployment::factory()->forProject($project)->create(['total_size' => 700]);
        Deployment::factory()->forProject($project)->create(['total_size' => 300]);

        $this->assertDashboard($user, [], function (Assert $page): void {
            $page->where('stats.storageBytes', 1000);
        });
    }
}
