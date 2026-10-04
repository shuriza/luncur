<?php

namespace Tests\Support;

use App\Contracts\CheckoutProvider;
use App\Models\User;

/**
 * A provider that is present but not configured, used to prove the plan page
 * offers no purchase action when nothing can actually charge or record a
 * request.
 */
class UnconfiguredCheckoutProvider implements CheckoutProvider
{
    public function name(): string
    {
        return 'unconfigured';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function takesPayment(): bool
    {
        return true;
    }

    public function startCheckout(User $user, string $plan): ?array
    {
        return null;
    }
}
