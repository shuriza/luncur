<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\ProjectMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProjectMembershipService
{
    /** @return array{invitation: ProjectInvitation, token: string} */
    public function invite(Project $project, User $actor, string $email, string $role): array
    {
        $email = mb_strtolower(trim($email));
        $this->assertGrantAllowed($project, $actor, $role);
        if ($email === mb_strtolower((string) $project->user?->email)) {
            throw ValidationException::withMessages(['email' => 'Pemilik proyek tidak perlu diundang.']);
        }

        $member = $project->members()->whereHas('user', fn ($query) => $query->whereRaw('LOWER(email) = ?', [$email]))->first();
        if ($member instanceof ProjectMember) {
            throw ValidationException::withMessages(['email' => 'Akun ini sudah menjadi anggota proyek.']);
        }

        $owner = $project->user;
        if (! $owner instanceof User) {
            throw ValidationException::withMessages(['membership' => 'Pemilik proyek tidak tersedia.']);
        }
        app(AccountPlanService::class)->assertCanAddMember($project, $owner);

        return DB::transaction(function () use ($project, $actor, $email, $role): array {
            ProjectInvitation::query()
                ->where('project_id', $project->id)
                ->where('email', $email)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $token = Str::random(48);
            $invitation = $project->invitations()->create([
                'created_by' => $actor->id,
                'email' => $email,
                'role' => $role,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDays(7),
            ]);

            ActivityEvent::create([
                'project_id' => $project->id,
                'actor_id' => $actor->id,
                'action' => 'member_invited',
                'details' => ['email' => $email, 'role' => $role],
            ]);

            return ['invitation' => $invitation, 'token' => $token];
        });
    }

    public function accept(User $user, string $token): ProjectMember
    {
        return DB::transaction(function () use ($user, $token): ProjectMember {
            $invitation = ProjectInvitation::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if (! $invitation instanceof ProjectInvitation
                || $invitation->accepted_at !== null
                || $invitation->revoked_at !== null
                || $invitation->expires_at->isPast()) {
                throw ValidationException::withMessages(['invitation' => 'Undangan sudah tidak berlaku.']);
            }

            if (mb_strtolower($user->email) !== $invitation->email || $user->email_verified_at === null) {
                throw ValidationException::withMessages(['invitation' => 'Masuk dengan alamat email terverifikasi yang menerima undangan.']);
            }

            $project = $invitation->project;
            if ($project->trashed() || $project->isSuspended()) {
                throw ValidationException::withMessages(['invitation' => 'Proyek ini sedang tidak tersedia.']);
            }

            $member = $project->members()->updateOrCreate(
                ['user_id' => $user->id],
                ['role' => $invitation->role],
            );
            $invitation->forceFill(['accepted_at' => now()])->save();
            ActivityEvent::create([
                'project_id' => $project->id,
                'actor_id' => $user->id,
                'action' => 'member_joined',
                'details' => ['role' => $invitation->role],
            ]);

            return $member;
        });
    }

    public function remove(Project $project, User $actor, ProjectMember $member): void
    {
        if ($member->project_id !== $project->id) {
            abort(404);
        }
        if ($member->role === ProjectMember::ROLE_ADMIN && $actor->id !== $project->user_id) {
            abort(403);
        }

        $member->delete();
        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => 'member_removed',
            'details' => ['member_id' => $member->user_id],
        ]);
    }

    public function revoke(Project $project, ProjectInvitation $invitation): void
    {
        abort_unless($invitation->project_id === $project->id, 404);
        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => auth()->id(),
            'action' => 'member_invitation_revoked',
            'details' => ['email' => $invitation->email],
        ]);
        $invitation->forceFill(['revoked_at' => now()])->save();
    }

    private function assertGrantAllowed(Project $project, User $actor, string $role): void
    {
        if (! in_array($role, ProjectMember::ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'Peran kolaborator tidak valid.']);
        }
        if ($role === ProjectMember::ROLE_ADMIN && $actor->id !== $project->user_id) {
            abort(403);
        }
    }
}
