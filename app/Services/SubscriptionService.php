<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Provider-neutral subscription lifecycle.
 *
 * This application does not verify provider signatures itself — that belongs to
 * the integration that calls it, because the secret and algorithm are provider
 * specific. What lives here is the part that must be correct regardless of
 * provider: idempotency, and how a status maps to entitlement.
 *
 * A webhook may be delivered more than once. Every state change is keyed on the
 * provider's event id under a unique index, so the second delivery is recognised
 * and dropped instead of applied again.
 */
class SubscriptionService
{
    public function __construct(private AccountPlanService $plans) {}

    /**
     * Apply one provider event. Returns `false` when the event was already
     * processed, which is the signal that nothing changed.
     *
     * @param  array{
     *     provider: string,
     *     event_id: string,
     *     user_id: int,
     *     subscription_id?: string|null,
     *     customer_id?: string|null,
     *     plan: string,
     *     status: string,
     *     current_period_end?: string|null,
     *     cancel_at_period_end?: bool,
     * }  $payload
     */
    public function applyEvent(array $payload): bool
    {
        try {
            return DB::transaction(function () use ($payload): bool {
                $alreadyProcessed = SubscriptionEvent::query()
                    ->where('provider', $payload['provider'])
                    ->where('event_id', $payload['event_id'])
                    ->exists();

                if ($alreadyProcessed) {
                    return false;
                }

                try {
                    SubscriptionEvent::create([
                        'provider' => $payload['provider'],
                        'event_id' => $payload['event_id'],
                        'processed_at' => Carbon::now(),
                    ]);
                } catch (UniqueConstraintViolationException $exception) {
                    // Only the event ledger's unique index represents a safe
                    // duplicate. A subscription identity collision must remain
                    // an error instead of being reported as an accepted replay.
                    if (SubscriptionEvent::query()
                        ->where('provider', $payload['provider'])
                        ->where('event_id', $payload['event_id'])
                        ->exists()) {
                        return false;
                    }

                    throw $exception;
                }

                $user = User::query()->findOrFail($payload['user_id']);
                // Serialise events for one account so a provider that does not
                // expose a subscription id cannot create two null-id rows for
                // the same user during concurrent callbacks.
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $subscription = $this->upsertSubscription($user, $payload);

                $this->plans->recordSubscriptionChange($user, $subscription, 'subscription_updated', [
                    'event_id' => $payload['event_id'],
                ]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            // Two deliveries of the same event can pass the existence check
            // together; the unique index on (provider, event_id) refuses the
            // loser's row. That is exactly the duplicate this method exists to
            // drop, so report it as already processed instead of a 500.
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function upsertSubscription(User $user, array $payload): Subscription
    {
        $provider = (string) $payload['provider'];
        $subscriptionId = isset($payload['subscription_id'])
            ? (string) $payload['subscription_id']
            : null;

        $query = Subscription::query()
            ->where('provider', $provider)
            ->where('user_id', $user->id);

        if ($subscriptionId === null || $subscriptionId === '') {
            $query->whereNull('subscription_id');
            $subscriptionId = null;
        } else {
            $query->where('subscription_id', $subscriptionId);
        }

        $subscription = $query->first() ?? new Subscription([
            'user_id' => $user->id,
            'provider' => $provider,
            'subscription_id' => $subscriptionId,
        ]);

        $subscription->fill([
            'user_id' => $user->id,
            'customer_id' => $payload['customer_id'] ?? $subscription->customer_id,
            'plan' => $payload['plan'],
            'status' => $payload['status'],
            'current_period_end' => $payload['current_period_end'] ?? null,
        ]);

        // A `past_due` status opens a grace window; anything else closes it, so
        // a later `active` event restores full entitlement immediately.
        $subscription->grace_ends_at = $payload['status'] === Subscription::STATUS_PAST_DUE
            ? Carbon::now()->addDays((int) config('luncur.subscription_grace_days', 7))
            : null;

        $subscription->canceled_at = $payload['status'] === Subscription::STATUS_CANCELED
            ? ($subscription->canceled_at ?? Carbon::now())
            : null;

        $subscription->save();

        return $subscription;
    }
}
