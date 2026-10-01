<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;

class ProjectPolicy
{
    /**
     * Owners may see their own projects, including suspended and trashed ones.
     */
    public function view(User $user, Project $project): bool
    {
        return $project->user_id === $user->id
            || $project->members()->where('user_id', $user->id)->exists();
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Project $project): bool
    {
        return ! $project->trashed()
            && ($project->user_id === $user->id
                || $project->members()->where('user_id', $user->id)->whereIn('role', [ProjectMember::ROLE_ADMIN, ProjectMember::ROLE_EDITOR])->exists());
    }

    public function delete(User $user, Project $project): bool
    {
        return $project->user_id === $user->id;
    }

    public function restore(User $user, Project $project): bool
    {
        return $project->user_id === $user->id;
    }

    public function forceDelete(User $user, Project $project): bool
    {
        return $project->user_id === $user->id;
    }

    /**
     * Publishing, unpublishing, and rolling back are owner-only platform
     * operations, recorded as activity events.
     */
    public function publish(User $user, Project $project): bool
    {
        return ! $project->trashed() && ! $project->isSuspended()
            && ($project->user_id === $user->id
                || $project->members()->where('user_id', $user->id)->whereIn('role', [ProjectMember::ROLE_ADMIN, ProjectMember::ROLE_EDITOR])->exists());
    }

    public function manageMembers(User $user, Project $project): bool
    {
        return $project->user_id === $user->id
            || $project->members()->where('user_id', $user->id)->where('role', ProjectMember::ROLE_ADMIN)->exists();
    }

    public function manageSettings(User $user, Project $project): bool
    {
        return $project->user_id === $user->id
            || $project->members()->where('user_id', $user->id)->where('role', ProjectMember::ROLE_ADMIN)->exists();
    }
}
