<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Every backend capability must have a discoverable door, and a door an account
 * cannot open must not be shown.
 */
class OperatorNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_ordinary_account_is_not_told_it_can_operate(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.canOperate', false));
    }

    public function test_an_operator_is_told_it_can_operate(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'Operator@Example.test']);

        $this->actingAs($operator)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.canOperate', true));
    }

    public function test_the_operator_panel_lists_a_trashed_project_as_purgeable(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Terbuang', 'terbuang');
        $project->delete();

        $this->actingAs($operator)
            ->get(route('operator.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('operator/index')
                ->has('projects', 1)
                ->where('projects.0.isTrashed', true));
    }

    /**
     * The permanent purge route existed with no caller anywhere in the UI. The
     * panel now offers it for a trashed project, and refuses a live one.
     */
    public function test_the_operator_can_purge_a_trashed_project_from_the_panel(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Dibersihkan', 'dibersihkan');
        $project->delete();

        $this->actingAs($operator)
            ->delete(route('operator.purge', $project))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    }

    public function test_a_live_project_cannot_be_purged_from_the_panel(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $owner = User::factory()->create();
        $project = app(ProjectService::class)->create($owner, 'Hidup', 'hidup');

        $this->actingAs($operator)
            ->delete(route('operator.purge', $project))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('projects', ['id' => $project->id]);
    }

    public function test_an_ordinary_account_cannot_open_the_operator_panel(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('operator.index'))->assertForbidden();
    }

    /**
     * The members list lives in the project page's members tab. The old
     * standalone route now redirects there instead of rendering a duplicate
     * page, so an existing link still lands on the right view.
     */
    public function test_the_members_route_redirects_to_the_project_members_tab(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = app(ProjectService::class)->create($owner, 'Tim', 'tim');

        $this->actingAs($owner)
            ->get(route('projects.members.index', $project))
            ->assertRedirect(route('projects.show', ['project' => $project, 'tab' => 'members']));
    }

    public function test_a_project_viewer_who_is_not_a_member_cannot_reach_the_members_route(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = app(ProjectService::class)->create($owner, 'Privat', 'privat');
        $intruder = User::factory()->create();

        $this->actingAs($intruder)
            ->get(route('projects.members.index', $project))
            ->assertForbidden();
    }
}
