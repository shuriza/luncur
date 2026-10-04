<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectTrafficDay;
use App\Models\User;
use App\Services\ProjectTrafficService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Traffic retention: rows older than the analytics window are unreachable, so
 * the sweep reclaims space without changing any report a user can request.
 */
class TrafficRetentionTest extends TestCase
{
    use RefreshDatabase;

    private function project(): Project
    {
        return Project::factory()->for(User::factory())->create();
    }

    public function test_the_sweep_removes_rows_past_the_window_and_keeps_recent_ones(): void
    {
        $project = $this->project();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        ProjectTrafficDay::factory()->for($project)->on($today->toDateString())->create(['views' => 5]);
        ProjectTrafficDay::factory()->for($project)->on($today->subDays(120)->toDateString())->create(['views' => 9]);
        ProjectTrafficDay::factory()->for($project)->on($today->subDays(500)->toDateString())->create(['views' => 1]);

        $this->artisan('luncur:prune-traffic', ['--days' => 400])
            ->assertExitCode(0);

        $this->assertDatabaseCount('project_traffic_days', 2);
        $this->assertDatabaseHas('project_traffic_days', ['day' => $today->toDateString()]);
        $this->assertDatabaseHas('project_traffic_days', ['day' => $today->subDays(120)->toDateString()]);
        $this->assertDatabaseMissing('project_traffic_days', ['day' => $today->subDays(500)->toDateString()]);
    }

    public function test_the_sweep_defaults_to_the_configured_window(): void
    {
        config(['luncur.traffic_retention_days' => 30]);
        $project = $this->project();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        ProjectTrafficDay::factory()->for($project)->on($today->subDays(10)->toDateString())->create();
        ProjectTrafficDay::factory()->for($project)->on($today->subDays(60)->toDateString())->create();

        $this->artisan('luncur:prune-traffic')->assertExitCode(0);

        $this->assertDatabaseCount('project_traffic_days', 1);
        $this->assertDatabaseHas('project_traffic_days', ['day' => $today->subDays(10)->toDateString()]);
    }

    /**
     * A bad override must fail loudly. Falling back to zero would delete every
     * traffic row in one run, which is exactly the accident the guard prevents.
     */
    public function test_an_unusable_override_exits_non_zero_and_deletes_nothing(): void
    {
        $project = $this->project();
        $today = CarbonImmutable::now('UTC')->startOfDay();
        ProjectTrafficDay::factory()->for($project)->on($today->toDateString())->create(['views' => 1]);
        ProjectTrafficDay::factory()->for($project)->on($today->subDay()->toDateString())->create(['views' => 2]);
        ProjectTrafficDay::factory()->for($project)->on($today->subDays(2)->toDateString())->create(['views' => 3]);

        foreach (['abc', '', '0', '-5'] as $override) {
            $this->artisan('luncur:prune-traffic', ['--days' => $override])
                ->assertExitCode(1);
        }

        $this->assertDatabaseCount('project_traffic_days', 3);
    }

    public function test_pruning_does_not_change_a_report_within_the_window(): void
    {
        $project = $this->project();
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $service = app(ProjectTrafficService::class);

        ProjectTrafficDay::factory()->for($project)->on($today->toDateString())->forPath('/')->create(['views' => 4]);
        ProjectTrafficDay::factory()->for($project)->on($today->subDays(2)->toDateString())->forPath('/')->create(['views' => 6]);
        ProjectTrafficDay::factory()->for($project)->on($today->subDays(500)->toDateString())->forPath('/')->create(['views' => 100]);

        $before = $service->summary($project, 7);
        $this->assertSame(10, $before['totalViews']);

        $this->artisan('luncur:prune-traffic', ['--days' => 400])->assertExitCode(0);

        $after = $service->summary($project, 7);
        $this->assertSame($before, $after, 'Pruning outside the window must not change a 7-day report.');
    }

    public function test_the_model_aggregates_views_for_one_project_only(): void
    {
        $project = $this->project();
        $other = $this->project();

        ProjectTrafficDay::factory()->for($project)->create(['views' => 3]);
        ProjectTrafficDay::factory()->for($other)->create(['views' => 7]);

        $this->assertNotSame($project->id, $other->id);
        $this->assertSame(3, (int) ProjectTrafficDay::query()->where('project_id', $project->id)->sum('views'));
        $this->assertSame(7, (int) ProjectTrafficDay::query()->where('project_id', $other->id)->sum('views'));
    }
}
