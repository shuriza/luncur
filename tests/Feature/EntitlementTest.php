<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\User;
use App\Services\AccountPlanService;
use App\Services\EntitlementResolver;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Entitlement boundary: payment state is separate from the assigned plan, and
 * every quota/feature check reads one effective plan.
 */
class EntitlementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A subscription that still grants entitlement supplies the effective plan,
     * without touching the operator-assigned plan.
     */
    public function test_an_active_subscription_drives_the_effective_plan_without_editing_the_assigned_plan(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        Subscription::create([
            'user_id' => $user->id,
            'provider' => 'stripe',
            'subscription_id' => 'sub_123',
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => Carbon::now()->addMonth(),
        ]);

        $resolver = app(EntitlementResolver::class);

        $this->assertSame('studio', $resolver->effectivePlanKey($user));
        $this->assertSame('starter', $resolver->assignedPlanKey($user));
        $this->assertSame('starter', $user->fresh()->plan);

        // Quota and feature checks use the same effective plan.
        $plans = app(AccountPlanService::class);
        $this->assertSame(25, $plans->projectLimit($user));
        $this->assertTrue($plans->allowsCollaboration($user));
    }

    /**
     * A cancelled subscription keeps working until the paid period ends, then
     * lapses. Only then does the account fall back to its assigned plan.
     */
    public function test_a_cancelled_subscription_grants_until_the_period_ends(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $subscription = Subscription::create([
            'user_id' => $user->id,
            'provider' => 'stripe',
            'subscription_id' => 'sub_cancel',
            'plan' => 'studio',
            'status' => Subscription::STATUS_CANCELED,
            'current_period_end' => Carbon::now()->addDays(3),
        ]);

        $resolver = app(EntitlementResolver::class);
        $this->assertSame('starter', $resolver->effectivePlanKey($user), 'A cancelled subscription must not grant.');

        // A cancellation that still has a paid period left is represented as
        // active-until-period-end, which is what a provider sends.
        $subscription->update(['status' => Subscription::STATUS_ACTIVE]);
        $this->assertSame('studio', $resolver->effectivePlanKey($user->fresh()));

        $subscription->update(['current_period_end' => Carbon::now()->subDay()]);
        $this->assertSame('starter', $resolver->effectivePlanKey($user->fresh()), 'An expired period must lapse.');
    }

    /**
     * A past-due payment keeps entitlement through the grace window, then stops.
     */
    public function test_past_due_keeps_entitlement_through_the_grace_window(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $subscription = Subscription::create([
            'user_id' => $user->id,
            'provider' => 'stripe',
            'subscription_id' => 'sub_due',
            'plan' => 'studio',
            'status' => Subscription::STATUS_PAST_DUE,
            'grace_ends_at' => Carbon::now()->addDays(3),
        ]);

        $resolver = app(EntitlementResolver::class);
        $this->assertSame('studio', $resolver->effectivePlanKey($user));
        $this->assertSame(Subscription::STATUS_PAST_DUE, $resolver->paymentStatus($user));

        $subscription->update(['grace_ends_at' => Carbon::now()->subMinute()]);
        $this->assertSame('starter', $resolver->effectivePlanKey($user->fresh()), 'Past-due must lapse after grace.');
    }

    /**
     * The webhook path is idempotent: a redelivered event changes nothing the
     * second time.
     */
    public function test_a_redelivered_webhook_event_is_applied_once(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $service = app(SubscriptionService::class);

        $payload = [
            'provider' => 'stripe',
            'event_id' => 'evt_1',
            'user_id' => $user->id,
            'subscription_id' => 'sub_1',
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => Carbon::now()->addMonth()->toIso8601String(),
        ];

        $this->assertTrue($service->applyEvent($payload));
        $this->assertSame('studio', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));

        // Same event id, different (would-be) effect: it must be ignored.
        $this->assertFalse($service->applyEvent([...$payload, 'plan' => 'starter']));

        $this->assertSame(1, Subscription::query()->where('user_id', $user->id)->count());
        $this->assertSame('studio', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));
        $this->assertDatabaseCount('subscription_events', 1);
    }

    /**
     * An operator override outranks both the assigned plan and a subscription,
     * is recorded, and can be cleared to restore the exact previous state.
     */
    public function test_an_operator_override_wins_and_can_be_cleared(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $owner = User::factory()->create(['plan' => 'starter']);
        Subscription::create([
            'user_id' => $owner->id,
            'provider' => 'stripe',
            'subscription_id' => 'sub_x',
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => Carbon::now()->addMonth(),
        ]);

        $this->actingAs($operator)
            ->patch(route('operator.accounts.override', $owner), ['plan' => 'legacy', 'reason' => 'Insiden produksi'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('legacy', app(EntitlementResolver::class)->effectivePlanKey($owner->fresh()));
        $this->assertDatabaseHas('activity_events', ['action' => 'entitlement_override_set']);

        // The assigned plan and the subscription are untouched.
        $this->assertSame('starter', $owner->fresh()->plan);
        $this->assertSame('studio', $owner->fresh()->subscriptions()->first()->plan);

        $this->actingAs($operator)
            ->delete(route('operator.accounts.override.clear', $owner))
            ->assertRedirect()
            ->assertSessionHas('success');

        // Clearing restores the subscription-driven entitlement exactly.
        $this->assertSame('studio', app(EntitlementResolver::class)->effectivePlanKey($owner->fresh()));
        $this->assertDatabaseHas('activity_events', ['action' => 'entitlement_override_cleared']);
    }

    /**
     * An override requires a reason and a valid plan, and is operator-only.
     */
    public function test_an_override_requires_an_operator_a_valid_plan_and_a_reason(): void
    {
        config(['luncur.operator_emails' => ['operator@example.test']]);
        $operator = User::factory()->create(['email' => 'operator@example.test']);
        $owner = User::factory()->create(['plan' => 'starter']);

        $this->actingAs($owner)
            ->patch(route('operator.accounts.override', $owner), ['plan' => 'studio', 'reason' => 'x'])
            ->assertForbidden();

        $this->actingAs($operator)
            ->patch(route('operator.accounts.override', $owner), ['plan' => 'enterprise', 'reason' => 'x'])
            ->assertSessionHasErrors('plan');

        $this->actingAs($operator)
            ->patch(route('operator.accounts.override', $owner), ['plan' => 'studio', 'reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertNull($owner->fresh()->entitlement_override);
        $this->assertDatabaseMissing('activity_events', ['action' => 'entitlement_override_set']);
    }

    /**
     * The plans page reports the effective plan separately from the assigned
     * one, so a customer is not told their assigned tier is what is in force.
     */
    public function test_the_plans_page_reports_effective_and_assigned_plans_separately(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        Subscription::create([
            'user_id' => $user->id,
            'provider' => 'stripe',
            'subscription_id' => 'sub_page',
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => Carbon::now()->addMonth(),
        ]);

        $this->actingAs($user)
            ->get(route('plans.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('settings/plans')
                ->where('currentPlan', 'studio')
                ->where('assignedPlan', 'starter')
                ->where('paymentStatus', 'active')
                ->where('plans.1.collaboration', false)
                ->where('plans.2.collaboration', true));
    }
}
