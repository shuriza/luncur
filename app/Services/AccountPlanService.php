<?php

namespace App\Services;

use App\Models\Project;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class AccountPlanService
{
    /** @return array{label: string, projects: int, storage_bytes: int} */
    public function definition(User $user): array
    {
        $plans = config('luncur.plans', []);
        $plan = (string) $user->plan;

        return $plans[$plan] ?? $plans['starter'] ?? [
            'label' => 'Starter',
            'projects' => 5,
            'storage_bytes' => 1073741824,
        ];
    }

    public function projectLimit(User $user): int
    {
        return (int) $this->definition($user)['projects'];
    }

    public function storageLimit(User $user): int
    {
        return min(
            (int) config('luncur.account_storage_bytes', 10737418240),
            (int) $this->definition($user)['storage_bytes'],
        );
    }

    public function assertCanCreateProject(User $user): void
    {
        if ($user->projects()->count() >= $this->projectLimit($user)) {
            throw ValidationException::withMessages([
                'name' => 'Batas proyek pada paket '.$this->definition($user)['label'].' sudah tercapai. Tingkatkan paket atau hapus proyek di sampah.',
            ]);
        }
    }

    public function assertCanAddMember(Project $project, User $owner): void
    {
        if ($project->user_id !== $owner->id || $owner->plan !== 'studio') {
            throw ValidationException::withMessages([
                'membership' => 'Kolaborasi tim tersedia pada paket Studio untuk pemilik proyek.',
            ]);
        }
    }
}
