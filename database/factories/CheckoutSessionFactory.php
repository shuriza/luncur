<?php

namespace Database\Factories;

use App\Billing\WijayaPayCheckoutProvider;
use App\Models\CheckoutSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CheckoutSession>
 */
class CheckoutSessionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => WijayaPayCheckoutProvider::NAME,
            'ref_id' => 'LNCR-'.Str::ulid(),
            'plan' => 'studio',
            'amount' => 150000,
            'status' => CheckoutSession::STATUS_PENDING,
            'provider_reference' => null,
            'payload' => null,
            'paid_at' => null,
            'expires_at' => now()->addDay(),
        ];
    }

    /**
     * Indicate that the provider confirmed payment.
     */
    public function paid(): static
    {
        return $this->state(fn (): array => [
            'status' => CheckoutSession::STATUS_PAID,
            'paid_at' => now(),
        ]);
    }

    /**
     * Indicate that the payment window closed unpaid.
     */
    public function expired(): static
    {
        return $this->state(fn (): array => [
            'status' => CheckoutSession::STATUS_EXPIRED,
            'expires_at' => now()->subHour(),
        ]);
    }
}
