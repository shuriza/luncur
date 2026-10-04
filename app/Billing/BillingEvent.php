<?php

namespace App\Billing;

use App\Contracts\CheckoutProvider;
use App\Services\SubscriptionService;

/**
 * One provider event, translated into a shape the application understands.
 *
 * This is the boundary between a provider's vocabulary and this application's.
 * A provider adapter produces one of these; {@see SubscriptionService}
 * consumes it. Nothing provider specific travels past this point.
 */
final readonly class BillingEvent
{
    /**
     * @param  string  $eventId  the provider's own id, used for idempotency
     * @param  string  $provider  the provider name, matching {@see CheckoutProvider::name()}
     * @param  int  $userId  the account the subscription belongs to
     * @param  string  $plan  one of the keys in `config('luncur.plans')`
     * @param  string  $status  `active`, `past_due`, or `canceled`
     */
    public function __construct(
        public string $eventId,
        public string $provider,
        public int $userId,
        public string $plan,
        public string $status,
        public ?string $subscriptionId = null,
        public ?string $customerId = null,
        public ?string $currentPeriodEnd = null,
    ) {}

    /**
     * The neutral payload `SubscriptionService::applyEvent()` expects.
     *
     * @return array{
     *     provider: string,
     *     event_id: string,
     *     user_id: int,
     *     subscription_id: string|null,
     *     customer_id: string|null,
     *     plan: string,
     *     status: string,
     *     current_period_end: string|null,
     * }
     */
    public function toSubscriptionPayload(): array
    {
        return [
            'provider' => $this->provider,
            'event_id' => $this->eventId,
            'user_id' => $this->userId,
            'subscription_id' => $this->subscriptionId,
            'customer_id' => $this->customerId,
            'plan' => $this->plan,
            'status' => $this->status,
            'current_period_end' => $this->currentPeriodEnd,
        ];
    }
}
