<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\ProjectMember;
use App\Models\User;
use App\Notifications\ProjectInvitationNotification;
use App\Services\ProjectMembershipService;
use App\Services\ProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The invitation is the only way a collaborator joins a project, and the link
 * is the only credential that proves the right person was invited. These tests
 * drive the real HTTP routes so the redirects, the 403/404 boundaries, and the
 * notification are covered as a visitor experiences them.
 */
class ProjectInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function project(User $owner): Project
    {
        return app(ProjectService::class)->create($owner, 'Kolaborasi', 'kolaborasi');
    }

    /**
     * @return array{invitation: ProjectInvitation, token: string}
     */
    private function invite(User $owner, Project $project, string $email, string $role = 'editor'): array
    {
        return app(ProjectMembershipService::class)->invite($project, $owner, $email, $role);
    }

    public function test_inviting_a_collaborator_emails_the_acceptance_link(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);

        $this->actingAs($owner)
            ->post(route('projects.members.invite', $project), [
                'email' => 'Tamu@Example.test',
                'role' => 'viewer',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $invitation = $project->invitations()->firstOrFail();
        $this->assertSame('tamu@example.test', $invitation->email, 'The address must be normalised before it is stored.');
        $this->assertSame('viewer', $invitation->role);

        Notification::assertSentOnDemand(
            ProjectInvitationNotification::class,
            function (ProjectInvitationNotification $notification, array $channels, object $notifiable) use ($invitation): bool {
                $mail = $notifiable->routes['mail'] ?? null;

                return in_array('mail', $channels, true)
                    && $mail === $invitation->email
                    && str_contains($notification->toMail($notifiable)->actionUrl, '/invitations/');
            },
        );
    }

    public function test_a_guest_can_open_a_valid_invitation_page(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $invitation = $this->invite($owner, $project, 'baru@example.test', 'editor');

        $this->get(route('invitations.show', ['token' => $invitation['token']]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('projects/accept-invitation')
                ->where('projectName', 'Kolaborasi')
                ->where('email', 'baru@example.test')
                ->where('role', 'editor')
                ->where('valid', true));
    }

    public function test_an_invitation_that_was_accepted_revoked_or_expired_is_not_found(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);

        $accepted = $this->invite($owner, $project, 'a@example.test');
        $accepted['invitation']->forceFill(['accepted_at' => now()])->save();

        $revoked = $this->invite($owner, $project, 'b@example.test');
        $revoked['invitation']->forceFill(['revoked_at' => now()])->save();

        $expired = $this->invite($owner, $project, 'c@example.test');
        $expired['invitation']->forceFill(['expires_at' => now()->subMinute()])->save();

        foreach ([$accepted, $revoked, $expired] as $invitation) {
            $this->get(route('invitations.show', ['token' => $invitation['token']]))->assertNotFound();
        }
    }

    public function test_a_signed_in_user_with_a_different_address_cannot_view_the_invitation(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $invitation = $this->invite($owner, $project, 'dituju@example.test');
        $someoneElse = User::factory()->create(['email' => 'orang-lain@example.test']);

        $this->actingAs($someoneElse)
            ->get(route('invitations.show', ['token' => $invitation['token']]))
            ->assertForbidden();
    }

    public function test_the_invited_user_joins_the_project_and_is_redirected_to_it(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $invitation = $this->invite($owner, $project, 'editor@example.test', 'editor');
        $editor = User::factory()->create(['email' => 'editor@example.test']);

        $this->actingAs($editor)
            ->post(route('invitations.accept', ['token' => $invitation['token']]))
            ->assertRedirect(route('projects.show', $project))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('project_members', [
            'project_id' => $project->id,
            'user_id' => $editor->id,
            'role' => 'editor',
        ]);
        $this->assertNotNull($invitation['invitation']->fresh()->accepted_at);
        $this->assertDatabaseHas('activity_events', ['project_id' => $project->id, 'action' => 'member_joined']);
    }

    public function test_an_invitation_cannot_be_accepted_with_an_unverified_address(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $invitation = $this->invite($owner, $project, 'belum@example.test');
        $unverified = User::factory()->unverified()->create(['email' => 'belum@example.test']);

        $this->actingAs($unverified)
            ->post(route('invitations.accept', ['token' => $invitation['token']]))
            ->assertSessionHasErrors('invitation');

        $this->assertDatabaseMissing('project_members', ['project_id' => $project->id, 'user_id' => $unverified->id]);
    }

    public function test_a_project_that_is_suspended_cannot_accept_new_members(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $invitation = $this->invite($owner, $project, 'nanti@example.test');
        $project->forceFill(['suspended_at' => now(), 'suspension_reason' => 'Tinjauan.'])->save();
        $guest = User::factory()->create(['email' => 'nanti@example.test']);

        $this->actingAs($guest)
            ->post(route('invitations.accept', ['token' => $invitation['token']]))
            ->assertSessionHasErrors('invitation');

        $this->assertDatabaseMissing('project_members', ['project_id' => $project->id, 'user_id' => $guest->id]);
    }

    public function test_an_owner_can_remove_a_member_but_an_admin_member_cannot_remove_another_admin(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $other = User::factory()->create(['email' => 'lain@example.test']);
        app(ProjectMembershipService::class)->accept($admin, $this->invite($owner, $project, $admin->email, 'admin')['token']);
        app(ProjectMembershipService::class)->accept($other, $this->invite($owner, $project, $other->email, 'admin')['token']);
        $otherMember = $project->members()->where('user_id', $other->id)->firstOrFail();

        $this->actingAs($admin)
            ->delete(route('projects.members.remove', [$project, $otherMember]))
            ->assertForbidden();

        $this->actingAs($owner)
            ->delete(route('projects.members.remove', [$project, $otherMember]))
            ->assertRedirect();

        $this->assertDatabaseMissing('project_members', ['project_id' => $project->id, 'user_id' => $other->id]);
    }

    public function test_a_member_from_another_project_cannot_be_removed_through_this_project(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $otherProject = app(ProjectService::class)->create($owner, 'Lain', 'lain');
        $member = ProjectMember::factory()->forProject($otherProject)->create();

        $this->actingAs($owner)
            ->delete(route('projects.members.remove', [$project, $member]))
            ->assertNotFound();
    }

    public function test_the_owner_can_revoke_a_pending_invitation(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $invitation = $this->invite($owner, $project, 'batal@example.test');

        $this->actingAs($owner)
            ->delete(route('projects.members.revoke', [$project, $invitation['invitation']]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNotNull($invitation['invitation']->fresh()->revoked_at);

        // The revoked link no longer opens.
        $this->get(route('invitations.show', ['token' => $invitation['token']]))->assertNotFound();
    }

    public function test_a_viewer_cannot_manage_members(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = $this->project($owner);
        $viewer = User::factory()->create(['email' => 'lihat@example.test']);
        app(ProjectMembershipService::class)->accept($viewer, $this->invite($owner, $project, $viewer->email, 'viewer')['token']);

        $this->actingAs($viewer)
            ->post(route('projects.members.invite', $project), ['email' => 'x@example.test', 'role' => 'editor'])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->delete(route('projects.members.revoke', [$project, ProjectInvitation::factory()->forProject($project)->create()]))
            ->assertForbidden();
    }
}
