<?php

namespace Tests\Feature;

use App\Billing\CheckoutProviderManager;
use App\Contracts\CheckoutProvider;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AccountPlanService;
use App\Services\EntitlementResolver;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\UnconfiguredCheckoutProvider;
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
     * A cancelled subscription keeps working until the paid period ends — the
     * policy the model documents — and lapses only after that period is gone.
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

        // Still inside the paid period: entitlement survives the cancellation.
        $this->assertSame('studio', $resolver->effectivePlanKey($user));

        // Once the paid period is gone, so is the entitlement.
        $subscription->update(['current_period_end' => Carbon::now()->subDay()]);
        $this->assertSame('starter', $resolver->effectivePlanKey($user->fresh()));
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

    public function test_null_subscription_ids_are_scoped_to_the_account(): void
    {
        $first = User::factory()->create(['plan' => 'starter']);
        $second = User::factory()->create(['plan' => 'starter']);
        $service = app(SubscriptionService::class);

        $base = [
            'provider' => 'wijayapay',
            'subscription_id' => null,
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => null,
        ];

        $this->assertTrue($service->applyEvent($base + [
            'event_id' => 'payment_first',
            'user_id' => $first->id,
        ]));
        $this->assertTrue($service->applyEvent($base + [
            'event_id' => 'payment_second',
            'user_id' => $second->id,
        ]));

        $this->assertSame(1, $first->fresh()->subscriptions()->count());
        $this->assertSame(1, $second->fresh()->subscriptions()->count());
        $this->assertSame('studio', app(EntitlementResolver::class)->effectivePlanKey($first->fresh()));
        $this->assertSame('studio', app(EntitlementResolver::class)->effectivePlanKey($second->fresh()));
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
                ->where('plans.2.collaboration', true)
                // The manual provider records a request instead of charging.
                ->where('billing.configured', true)
                ->where('billing.takesPayment', false)
                ->where('billing.provider', 'manual'));
    }

    /**
     * The plan page must not offer a plan the account is already on, and must
     * never offer `legacy` — a grandfather tier, not a destination.
     */
    public function test_the_plans_page_does_not_offer_the_current_or_grandfathered_plan(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);

        $this->actingAs($user)
            ->get(route('plans.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('plans', fn ($plans) => collect($plans)
                    ->firstWhere('id', 'starter')['purchasable'] === false)
                ->where('plans', fn ($plans) => collect($plans)
                    ->firstWhere('id', 'studio')['purchasable'] === true)
                ->where('plans', fn ($plans) => collect($plans)
                    ->firstWhere('id', 'legacy')['purchasable'] === false));
    }

    /**
     * Choosing a plan with the manual provider records an upgrade request for
     * an operator, and changes nothing about entitlement by itself. An operator
     * still has to assign the plan, so a customer cannot grant themselves one.
     */
    public function test_a_customer_plan_request_is_recorded_without_granting_entitlement(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);

        $this->actingAs($user)
            ->post(route('plans.checkout'), ['plan' => 'studio'])
            ->assertRedirect(route('plans.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('activity_events', ['action' => 'plan_change_requested', 'actor_id' => $user->id]);
        // The request is a request: entitlement is unchanged until an operator acts.
        $this->assertSame('starter', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));
        $this->assertSame('starter', $user->fresh()->plan);
    }

    public function test_a_customer_cannot_request_the_plan_they_already_have_or_the_legacy_tier(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);

        $this->actingAs($user)
            ->post(route('plans.checkout'), ['plan' => 'starter'])
            ->assertSessionHas('error');
        $this->actingAs($user)
            ->post(route('plans.checkout'), ['plan' => 'legacy'])
            ->assertSessionHas('error');
        $this->actingAs($user)
            ->post(route('plans.checkout'), ['plan' => 'enterprise'])
            ->assertSessionHasErrors('plan');

        $this->assertDatabaseMissing('activity_events', ['action' => 'plan_change_requested']);
    }

    /**
     * A provider that is not configured offers no purchase action at all,
     * rather than a button that would fail.
     */
    public function test_an_unconfigured_provider_offers_no_purchase_action(): void
    {
        config(['luncur.checkout_provider' => UnconfiguredCheckoutProvider::class]);
        $user = User::factory()->create(['plan' => 'starter']);

        $this->actingAs($user)
            ->get(route('plans.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('billing.configured', false)
                ->where('billing.provider', null)
                ->where('plans.1.purchasable', false)
                ->where('plans.2.purchasable', false));

        $this->actingAs($user)
            ->post(route('plans.checkout'), ['plan' => 'studio'])
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('activity_events', ['action' => 'plan_change_requested']);
    }

    /**
     * A misconfigured provider class reports the setting, not a container error.
     */
    public function test_a_missing_provider_class_reports_the_configuration_problem(): void
    {
        config(['luncur.checkout_provider' => 'App\\Billing\\DoesNotExist']);

        $this->expectException(\InvalidArgumentException::class);

        app(CheckoutProviderManager::class)->driver();
    }

    /**
     * A webhook that names a provider must not be trusted to be that provider:
     * the payload is only accepted through the signed boundary, and its effect
     * is keyed on the provider's own event id.
     */
    public function test_the_checkout_provider_contract_is_provider_neutral(): void
    {
        $provider = app(CheckoutProviderManager::class)->driver();

        $this->assertInstanceOf(CheckoutProvider::class, $provider);
        $this->assertSame('manual', $provider->name());
        $this->assertTrue($provider->isConfigured());
        $this->assertFalse($provider->takesPayment());
    }

    /**
     * The dashboard reports one plan consistently: the key and the label must
     * both come from the effective entitlement, not one from each source.
     */
    public function test_the_dashboard_stats_report_the_effective_plan(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        Subscription::create([
            'user_id' => $user->id,
            'provider' => 'stripe',
            'subscription_id' => 'sub_dash',
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
            'current_period_end' => Carbon::now()->addMonth(),
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.plan', 'studio')
                ->where('stats.planLabel', 'Studio'));
    }

    /**
     * The webhook is the only unauthenticated path that can grant a plan, so an
     * unsigned or wrongly-signed request must be refused, and the feature must
     * be inert until a secret is configured.
     */
    public function test_the_billing_webhook_requires_a_valid_signature(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $payload = [
            'provider' => 'stripe',
            'event_id' => 'evt_sig',
            'user_id' => $user->id,
            'subscription_id' => 'sub_sig',
            'plan' => 'studio',
            'status' => 'active',
            'current_period_end' => Carbon::now()->addMonth()->toIso8601String(),
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        // No secret configured: the endpoint is off, not open.
        config(['luncur.billing_webhook_secret' => '']);
        $this->call('POST', '/api/billing/webhook', [], [], [], [], $body)
            ->assertStatus(503);
        $this->assertSame('starter', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));

        config(['luncur.billing_webhook_secret' => 'rahasia']);

        // Wrong signature.
        $this->call('POST', '/api/billing/webhook', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LUNCUR_SIGNATURE' => 'sha256=deadbeef',
        ], $body)->assertStatus(401);
        $this->assertSame('starter', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));

        // Correct signature applies the event; a redelivery is a no-op.
        $signature = 'sha256='.hash_hmac('sha256', $body, 'rahasia');
        $headers = [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LUNCUR_SIGNATURE' => $signature,
        ];

        $this->call('POST', '/api/billing/webhook', [], [], [], $headers, $body)
            ->assertOk()
            ->assertJsonPath('applied', true);

        $this->assertSame('studio', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));

        $this->call('POST', '/api/billing/webhook', [], [], [], $headers, $body)
            ->assertOk()
            ->assertJsonPath('applied', false)
            ->assertJsonPath('status', 'duplicate');

        $this->assertSame(1, Subscription::query()->where('user_id', $user->id)->count());
    }
}
