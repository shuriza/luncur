<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\User;

/**
 * The single place that answers "what is this account entitled to?".
 *
 * Every quota and feature check funnels through here, so an account's effective
 * plan is decided once, from one precedence rule, rather than re-derived at each
 * call site from `users.plan`:
 *
 *  1. An active operator override wins. This exists for incidents and support,
 *     and is recorded so it can be audited and cleared.
 *  2. Otherwise, a subscription that still grants entitlement supplies its plan.
 *  3. Otherwise, the plan an operator assigned directly (`users.plan`).
 *
 * This keeps payment state (`subscriptions`) separate from the assigned plan
 * (`users.plan`) while still letting a payment integration drive entitlement.
 */
class EntitlementResolver
{
    public function effectivePlanKey(User $user): string
    {
        $override = $user->entitlement_override;
        if (is_string($override) && $override !== '' && $this->isKnownPlan($override)) {
            return $override;
        }

        $subscription = $this->grantingSubscription($user);
        if ($subscription instanceof Subscription && $this->isKnownPlan($subscription->plan)) {
            return $subscription->plan;
        }

        $plan = (string) $user->plan;

        return $plan !== '' ? $plan : 'starter';
    }

    /**
     * The plan the account would fall back to with no override and no active
     * subscription — the operator-assigned plan.
     */
    public function assignedPlanKey(User $user): string
    {
        $plan = (string) $user->plan;

        return $plan !== '' ? $plan : 'starter';
    }

    /**
     * The most recent subscription that still grants its plan, if any.
     */
    public function grantingSubscription(User $user): ?Subscription
    {
        // Read the relation, not a fresh query: a caller that eager-loaded
        // subscriptions pays nothing here, and one that did not still loads them
        // once and reuses the result.
        return $user->subscriptions
            ->sortByDesc('created_at')
            ->first(fn (Subscription $subscription): bool => $subscription->grantsEntitlement());
    }

    /**
     * Payment status as reported by the provider, or `null` when no subscription
     * is linked. This is deliberately separate from the effective plan: an
     * account can be `past_due` and still entitled during its grace window.
     */
    public function paymentStatus(User $user): ?string
    {
        $subscription = $user->subscriptions->sortByDesc('created_at')->first();

        return $subscription?->status;
    }

    public function isKnownPlan(string $plan): bool
    {
        return array_key_exists($plan, (array) config('luncur.plans', []));
    }
}
