<?php

namespace Database\Factories;

use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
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
            'provider' => 'manual',
            'customer_id' => null,
            'subscription_id' => null,
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => now()->addMonth(),
            'grace_ends_at' => null,
            'canceled_at' => null,
        ];
    }

    /**
     * Indicate that a payment is late but the grace window is still open.
     */
    public function pastDue(?string $graceEndsAt = null): static
    {
        return $this->state(fn (): array => [
            'status' => Subscription::STATUS_PAST_DUE,
            'grace_ends_at' => $graceEndsAt === null ? now()->addDays(7) : $graceEndsAt,
        ]);
    }

    /**
     * Indicate that the subscription was canceled but is paid up to period end.
     */
    public function canceled(): static
    {
        return $this->state(fn (): array => [
            'status' => Subscription::STATUS_CANCELED,
            'canceled_at' => now(),
            'current_period_end' => now()->addDays(10),
        ]);
    }

    /**
     * Indicate that the subscription lapsed and no longer grants its plan.
     */
    public function lapsed(): static
    {
        return $this->state(fn (): array => [
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => now()->subDay(),
        ]);
    }
}
