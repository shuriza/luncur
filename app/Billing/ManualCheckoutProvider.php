<?php

namespace App\Billing;

use App\Contracts\CheckoutProvider;
use App\Models\ActivityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The provider-neutral fallback: an upgrade request, not a payment.
 *
 * This installation has no payment provider configured. Rather than showing a
 * disabled button, the plan page records an explicit upgrade request as an
 * activity event, so the flow from "customer wants Studio" to "operator assigns
 * Studio" is real and testable. An operator sees the request in the platform
 * audit and assigns the plan with the existing operator action.
 *
 * This is the only provider that is always configured, which is what makes the
 * plan page usable on a fresh install. A real provider adapter replaces it by
 * being registered in `config/luncur.php`; nothing else changes.
 */
class ManualCheckoutProvider implements CheckoutProvider
{
    public const NAME = 'manual';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Always available: the request is recorded, not charged.
     */
    public function isConfigured(): bool
    {
        return true;
    }

    /**
     * No money changes hands. The plan page must say "request", not "pay".
     */
    public function takesPayment(): bool
    {
        return false;
    }

    /**
     * Record the request and send the customer back to the plan page. There is
     * no external checkout to visit, so the redirect target is the page itself.
     *
     * @return array{url: string, external_id: string}
     */
    public function startCheckout(User $user, string $plan): array
    {
        $externalId = DB::transaction(function () use ($user, $plan): string {
            $event = ActivityEvent::create([
                'project_id' => null,
                'actor_id' => $user->id,
                'action' => 'plan_change_requested',
                'details' => [
                    'account_id' => $user->id,
                    'email' => $user->email,
                    'requested_plan' => $plan,
                ],
            ]);

            // The request is identified by its own activity row, so an operator
            // reading the audit can point at exactly one request.
            return 'manual-'.$event->id;
        });

        return [
            'url' => route('plans.index'),
            'external_id' => $externalId,
        ];
    }
}
