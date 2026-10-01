<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Account storage accounting.
 *
 * Every immutable revision counts, not only the active one, because all of them
 * occupy disk. A pending job reserves its estimated size so two uploads running
 * at once cannot both pass the check and exceed the limit together.
 */
class StorageQuotaService
{
    public function limit(): int
    {
        $user = auth()->user();

        return $user instanceof User
            ? app(AccountPlanService::class)->storageLimit($user)
            : app(AccountPlanService::class)->storageLimit(new User(['plan' => 'legacy']));
    }

    public function used(User $user): int
    {
        return (int) Deployment::query()
            ->join('projects', 'projects.id', '=', 'deployments.project_id')
            ->where('projects.user_id', $user->id)
            ->sum('deployments.total_size');
    }

    public function reserved(User $user): int
    {
        return (int) Deployment::query()
            ->join('projects', 'projects.id', '=', 'deployments.project_id')
            ->where('projects.user_id', $user->id)
            ->sum('deployments.reserved_size');
    }

    public function remaining(User $user): int
    {
        return max(0, $this->limitFor($user) - $this->used($user) - $this->reserved($user));
    }

    /**
     * @return array{used: int, reserved: int, limit: int, remaining: int, percent: float}
     */
    public function summary(User $user): array
    {
        return $this->summaryFor($user);
    }

    /**
     * Refuse work that would push the account past its limit.
     */
    public function assertCapacity(User $user, int $incomingBytes): void
    {
        if ($incomingBytes > $this->remaining($user)) {
            throw ValidationException::withMessages([
                'upload' => 'Penyimpanan akun tidak cukup. Hapus revisi lama atau proyek di sampah untuk melanjutkan.',
            ]);
        }
    }

    public function limitFor(User $user): int
    {
        return app(AccountPlanService::class)->storageLimit($user);
    }

    /** @return array{used: int, reserved: int, limit: int, remaining: int, percent: float} */
    public function summaryFor(User $user): array
    {
        $used = $this->used($user);
        $reserved = $this->reserved($user);
        $limit = $this->limitFor($user);

        return [
            'used' => $used,
            'reserved' => $reserved,
            'limit' => $limit,
            'remaining' => max(0, $limit - $used - $reserved),
            'percent' => $limit > 0 ? round((($used + $reserved) / $limit) * 100, 1) : 0.0,
        ];
    }

    /**
     * Whether a project is a candidate for the trash because of its own size.
     *
     * Reported, never acted on automatically: deleting user work is always an
     * explicit decision.
     */
    public function projectUsage(Project $project): int
    {
        return (int) $project->deployments()->sum('total_size');
    }
}
