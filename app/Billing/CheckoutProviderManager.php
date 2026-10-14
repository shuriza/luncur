<?php

namespace App\Billing;

use App\Contracts\CheckoutProvider;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Resolves the configured checkout provider.
 *
 * The class name lives in config so a deployment can swap providers without a
 * code change. Resolving it here — instead of `app()` at each call site — keeps
 * the failure mode clear: a misconfigured class name reports which setting is
 * wrong rather than a container error deep in a controller.
 */
class CheckoutProviderManager
{
    public function __construct(private Container $container) {}

    public function driver(): CheckoutProvider
    {
        $class = config('luncur.checkout_provider', ManualCheckoutProvider::class);

        // An empty value means "no provider configured", not "a provider named
        // the empty string": a fresh install copies .env.example, where the key
        // is present but blank, and must still fall back to the manual provider.
        if (! is_string($class) || $class === '') {
            $class = ManualCheckoutProvider::class;
        }

        if (! class_exists($class)) {
            throw new InvalidArgumentException(
                'Konfigurasi luncur.checkout_provider menunjuk kelas yang tidak ada.',
            );
        }

        $provider = $this->container->make($class);

        if (! $provider instanceof CheckoutProvider) {
            throw new InvalidArgumentException(
                'Kelas luncur.checkout_provider harus mengimplementasikan '.CheckoutProvider::class.'.',
            );
        }

        return $provider;
    }

    /**
     * The provider name stored on subscriptions and events, or `null` when the
     * provider is not configured to charge anything.
     */
    public function configuredName(): ?string
    {
        $provider = $this->driver();

        return $provider->isConfigured() ? $provider->name() : null;
    }
}
