<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\Project;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Account plans: the definition of a plan, and the operations that change what
 * an account is entitled to.
 *
 * The effective plan always comes from {@see EntitlementResolver}, so quotas
 * and feature gates read the same answer everywhere. This class only defines
 * plans and records the changes.
 */
class AccountPlanService
{
    public function __construct(private EntitlementResolver $entitlements) {}

    /** @return array{label: string, projects: int, storage_bytes: int} */
    public function definition(User $user): array
    {
        return $this->definitionFor($this->entitlements->effectivePlanKey($user));
    }

    /** @return array{label: string, projects: int, storage_bytes: int} */
    public function definitionFor(string $plan): array
    {
        $plans = config('luncur.plans', []);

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
        if ($project->user_id !== $owner->id || ! $this->allowsCollaboration($owner)) {
            throw ValidationException::withMessages([
                'membership' => 'Kolaborasi tim tersedia pada paket Studio untuk pemilik proyek.',
            ]);
        }
    }

    /**
     * Whether the account's effective plan includes team collaboration.
     *
     * Derived from the plan definition rather than a hard-coded plan key, so a
     * plan that gains or loses the feature is described in one place.
     */
    public function allowsCollaboration(User $user): bool
    {
        $plans = (array) config('luncur.plans', []);
        $key = $this->entitlements->effectivePlanKey($user);

        return (bool) ($plans[$key]['collaboration'] ?? false);
    }

    /**
     * Direct assignment by an operator. This sets the fallback plan and is
     * recorded as an entitlement change.
     */
    public function assign(User $actor, User $account, string $plan): bool
    {
        $this->assertKnownPlan($plan);

        if ($account->plan === $plan) {
            return false;
        }

        $previous = $account->plan;
        $account->forceFill(['plan' => $plan])->save();

        $this->record($actor, $account, 'account_plan_changed', [
            'from' => $previous,
            'to' => $plan,
        ]);

        return true;
    }

    /**
     * Pin an entitlement during an incident or support case.
     *
     * The override outranks both the assigned plan and any subscription, so it
     * must be recorded with who set it and why. It never edits `users.plan`, so
     * clearing it restores exactly the previous state.
     */
    public function setOverride(User $actor, User $account, string $plan, string $reason): bool
    {
        $this->assertKnownPlan($plan);

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Alasan override wajib diisi.']);
        }

        if ($account->entitlement_override === $plan) {
            return false;
        }

        $previous = $account->entitlement_override;
        $account->forceFill([
            'entitlement_override' => $plan,
            'entitlement_override_reason' => $reason,
            'entitlement_override_by' => $actor->id,
            'entitlement_override_at' => Carbon::now(),
        ])->save();

        $this->record($actor, $account, 'entitlement_override_set', [
            'from' => $previous,
            'to' => $plan,
            'reason' => $reason,
        ]);

        return true;
    }

    public function clearOverride(User $actor, User $account): bool
    {
        if ($account->entitlement_override === null) {
            return false;
        }

        $previous = $account->entitlement_override;
        $account->forceFill([
            'entitlement_override' => null,
            'entitlement_override_reason' => null,
            'entitlement_override_by' => null,
            'entitlement_override_at' => null,
        ])->save();

        $this->record($actor, $account, 'entitlement_override_cleared', [
            'from' => $previous,
        ]);

        return true;
    }

    /**
     * Record a webhook-driven subscription change as an entitlement event.
     *
     * @param  array<string, mixed>  $details
     */
    public function recordSubscriptionChange(User $account, Subscription $subscription, string $action, array $details = []): void
    {
        ActivityEvent::create([
            'project_id' => null,
            'actor_id' => null,
            'action' => $action,
            'details' => [
                'account_id' => $account->id,
                'email' => $account->email,
                'provider' => $subscription->provider,
                'plan' => $subscription->plan,
                'status' => $subscription->status,
                ...$details,
            ],
        ]);
    }

    private function assertKnownPlan(string $plan): void
    {
        if (! $this->entitlements->isKnownPlan($plan)) {
            throw ValidationException::withMessages(['plan' => 'Paket akun tidak valid.']);
        }
    }

    /** @param array<string, mixed> $details */
    private function record(User $actor, User $account, string $action, array $details): void
    {
        DB::transaction(function () use ($actor, $account, $action, $details): void {
            ActivityEvent::create([
                'project_id' => null,
                'actor_id' => $actor->id,
                'action' => $action,
                'details' => [
                    'account_id' => $account->id,
                    'email' => $account->email,
                    ...$details,
                ],
            ]);
        });
    }
}
