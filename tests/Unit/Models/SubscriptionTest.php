<?php

namespace Tests\Unit\Models;

use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Entitlement is granted by payment state, and the boundary between "still
 * entitled" and "lapsed" is the only thing that stops a paying customer being
 * locked out by a slow webhook.
 */
class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_active_subscription_with_a_future_period_grants_entitlement(): void
    {
        $subscription = Subscription::factory()->make([
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => now()->addDay(),
        ]);

        $this->assertTrue($subscription->grantsEntitlement());
    }

    public function test_an_active_subscription_that_reached_its_period_end_stops_granting(): void
    {
        $subscription = Subscription::factory()->make([
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => now()->subMinute(),
        ]);

        $this->assertFalse($subscription->grantsEntitlement());
    }

    public function test_an_active_subscription_without_a_period_grants_entitlement(): void
    {
        $subscription = Subscription::factory()->make([
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => null,
        ]);

        $this->assertTrue($subscription->grantsEntitlement());
    }

    public function test_a_past_due_subscription_grants_only_while_the_grace_window_is_open(): void
    {
        $open = Subscription::factory()->make([
            'status' => Subscription::STATUS_PAST_DUE,
            'grace_ends_at' => now()->addDay(),
        ]);
        $closed = Subscription::factory()->make([
            'status' => Subscription::STATUS_PAST_DUE,
            'grace_ends_at' => now()->subMinute(),
        ]);
        $missing = Subscription::factory()->make([
            'status' => Subscription::STATUS_PAST_DUE,
            'grace_ends_at' => null,
        ]);

        $this->assertTrue($open->grantsEntitlement());
        $this->assertFalse($closed->grantsEntitlement());
        $this->assertFalse($missing->grantsEntitlement());
    }

    public function test_a_cancellation_grants_until_the_paid_period_ends(): void
    {
        $paid = Subscription::factory()->make([
            'status' => Subscription::STATUS_CANCELED,
            'current_period_end' => now()->addDays(3),
        ]);
        $lapsed = Subscription::factory()->make([
            'status' => Subscription::STATUS_CANCELED,
            'current_period_end' => now()->subMinute(),
        ]);

        $this->assertTrue($paid->grantsEntitlement());
        $this->assertFalse($lapsed->grantsEntitlement());
    }

    public function test_an_unknown_status_never_grants_entitlement(): void
    {
        $subscription = Subscription::factory()->make([
            'status' => 'suspended',
            'current_period_end' => now()->addMonth(),
        ]);

        $this->assertFalse($subscription->grantsEntitlement());
    }
}
