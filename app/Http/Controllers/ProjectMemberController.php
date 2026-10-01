<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\ProjectMember;
use App\Notifications\ProjectInvitationNotification;
use App\Services\ProjectMembershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

class ProjectMemberController extends Controller
{
    public function __construct(private ProjectMembershipService $memberships) {}

    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        $canManage = Gate::forUser($request->user())->allows('manageMembers', $project);

        return Inertia::render('projects/members', [
            'project' => ['id' => $project->id, 'name' => $project->name],
            'canManage' => $canManage,
            'members' => $project->members()->with('user:id,name,email')->orderBy('created_at')->get()->map(fn (ProjectMember $member): array => [
                'id' => $member->id,
                'userId' => $member->user_id,
                'name' => $member->user->name,
                'email' => $member->user->email,
                'role' => $member->role,
            ]),
            'invitations' => $canManage
                ? $project->invitations()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->get()->map(fn (ProjectInvitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'role' => $invitation->role,
                    'expiresAt' => $invitation->expires_at->toIso8601String(),
                ])
                : [],
            'ownerId' => $project->user_id,
            'currentUserId' => $request->user()->id,
        ]);
    }

    public function invite(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageMembers', $project);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:admin,editor,viewer'],
        ]);
        $created = $this->memberships->invite($project, $request->user(), $data['email'], $data['role']);
        $url = route('invitations.accept', ['token' => $created['token']]);

        Notification::route('mail', $created['invitation']->email)
            ->notify(new ProjectInvitationNotification($project->name, $url));

        return back()->with('success', 'Undangan dikirim ke '.$created['invitation']->email.'. Buka inbox email untuk tautan penerimaan.');
    }

    public function acceptPage(string $token): Response|RedirectResponse
    {
        $invitation = ProjectInvitation::query()->where('token_hash', hash('sha256', $token))->firstOrFail();
        abort_if($invitation->accepted_at !== null || $invitation->revoked_at !== null || $invitation->expires_at->isPast(), 404);
        if (auth()->check() && mb_strtolower(auth()->user()->email) !== $invitation->email) {
            abort(403, 'Masuk dengan alamat email yang menerima undangan.');
        }

        return Inertia::render('projects/accept-invitation', [
            'projectName' => $invitation->project->name,
            'email' => $invitation->email,
            'role' => $invitation->role,
            'valid' => true,
            'acceptUrl' => route('invitations.accept', ['token' => $token]),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $member = $this->memberships->accept($request->user(), $token);

        return redirect()->route('projects.show', $member->project_id)->with('success', 'Undangan diterima.');
    }

    public function remove(Request $request, Project $project, ProjectMember $member): RedirectResponse
    {
        Gate::authorize('manageMembers', $project);
        abort_unless($member->project_id === $project->id, 404);
        $this->memberships->remove($project, $request->user(), $member);

        return back()->with('success', 'Akses anggota dicabut.');
    }

    public function revoke(Request $request, Project $project, ProjectInvitation $invitation): RedirectResponse
    {
        Gate::authorize('manageMembers', $project);
        abort_unless($invitation->project_id === $project->id, 404);
        $this->memberships->revoke($project, $invitation);

        return back()->with('success', 'Undangan dicabut.');
    }
}
