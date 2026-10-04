<?php

namespace App\Contracts;

use App\Models\User;
use App\Services\SubscriptionService;

/**
 * A checkout integration that can start a plan change and report what happened.
 *
 * The application never talks to a payment provider directly. It asks the
 * configured provider to start a checkout, and it accepts provider events
 * through one neutral shape. That keeps the domain model free of any one
 * provider, so a provider can be added or swapped without touching
 * `SubscriptionService`, the entitlement resolver, or the plan page.
 *
 * A provider implementation is responsible for:
 *  - returning a URL the browser should be sent to;
 *  - translating its own webhook into a {@see BillingEvent}.
 *
 * Signature verification lives with the provider, because the secret and
 * algorithm are provider specific. Idempotency and entitlement do not: those
 * stay in {@see SubscriptionService}.
 */
interface CheckoutProvider
{
    /**
     * A stable identifier for this provider, stored on `subscriptions.provider`
     * and `subscription_events.provider`.
     */
    public function name(): string;

    /**
     * Whether the provider is configured enough to start a checkout.
     *
     * When this is `false` the plan page offers no purchase action at all,
     * rather than a button that would fail.
     */
    public function isConfigured(): bool;

    /**
     * Whether starting a checkout takes money.
     *
     * A provider that only records a request (`false`) must not be described to
     * the customer as a payment, and a provider that charges (`true`) must
     * state the price. The plan page reads this to say the right thing.
     */
    public function takesPayment(): bool;

    /**
     * Begin a plan change for an account.
     *
     * @return array{url: string, external_id: string}|null `null` when the
     *                                                      provider cannot start a checkout for this request
     */
    public function startCheckout(User $user, string $plan): ?array;
}
