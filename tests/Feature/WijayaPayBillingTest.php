<?php

namespace Tests\Feature;

use App\Billing\WijayaPayCheckoutProvider;
use App\Models\CheckoutSession;
use App\Models\Subscription;
use App\Models\User;
use App\Services\EntitlementResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * WijayaPay checkout: the signed request that creates a payment, and the signed
 * callback that is the only thing allowed to activate a plan.
 */
class WijayaPayBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        config([
            'luncur.checkout_provider' => WijayaPayCheckoutProvider::class,
            'luncur.plan_prices' => ['starter' => 50000, 'studio' => 150000],
            'luncur.wijayapay.code_merchant' => 'WP123',
            'luncur.wijayapay.api_key' => '7575',
            'luncur.wijayapay.code_payment' => 'QRIS',
            'luncur.wijayapay.base_url' => 'https://gateway.wijayapay.test',
        ]);
    }

    public function test_it_is_unconfigured_without_credentials_or_prices(): void
    {
        $provider = app(WijayaPayCheckoutProvider::class);

        $this->assertTrue($provider->isConfigured());
        $this->assertTrue($provider->takesPayment());

        config(['luncur.wijayapay.api_key' => '']);
        $this->assertFalse($provider->isConfigured());

        config(['luncur.wijayapay.api_key' => '7575', 'luncur.plan_prices' => ['starter' => 0, 'studio' => 150000]]);
        $this->assertFalse($provider->isConfigured(), 'A plan with no price must not be sellable.');
    }

    public function test_starting_a_checkout_signs_the_request_and_records_the_session(): void
    {
        Http::fake([
            'gateway.wijayapay.test/*' => Http::response([
                'success' => true,
                'data' => [
                    'payment_method' => 'QRIS',
                    'trx_reference' => 'WPTRX825527',
                    'ref_id' => 'ignored-by-us',
                    'qr_string' => '0002010102122664...',
                    'qr_image' => 'https://wijayapay.test/qris/1.png',
                    'expired' => '2030-12-15 13:34:47',
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['plan' => 'starter']);
        $result = app(WijayaPayCheckoutProvider::class)->startCheckout($user, 'studio');

        $this->assertNotNull($result);
        $session = CheckoutSession::query()->firstOrFail();
        $this->assertSame('studio', $session->plan);
        $this->assertSame(150000, $session->amount);
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->status);
        $this->assertSame('WPTRX825527', $session->provider_reference);

        Http::assertSent(function ($request) use ($session): bool {
            $fields = $request->data();
            $expected = md5('WP123'.'7575'.$session->ref_id);

            return $request->url() === 'https://gateway.wijayapay.test/api/transaction/create'
                && $request->hasHeader('X-Signature', $expected)
                && $fields['code_merchant'] === 'WP123'
                && $fields['nominal'] === 150000
                && $fields['ref_id'] === $session->ref_id
                && $fields['code_payment'] === 'QRIS';
        });
    }

    public function test_a_rejected_request_does_not_leave_a_pending_session(): void
    {
        Http::fake(['gateway.wijayapay.test/*' => Http::response(['success' => false], 200)]);

        $user = User::factory()->create(['plan' => 'starter']);
        $this->assertNull(app(WijayaPayCheckoutProvider::class)->startCheckout($user, 'studio'));

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, CheckoutSession::query()->firstOrFail()->status);
    }

    public function test_a_signed_paid_callback_activates_the_plan(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $session = CheckoutSession::create([
            'user_id' => $user->id,
            'provider' => WijayaPayCheckoutProvider::NAME,
            'ref_id' => 'LNCR-studio-01H',
            'plan' => 'studio',
            'amount' => 150000,
            'status' => CheckoutSession::STATUS_PENDING,
        ]);

        $signature = md5('WP123'.'7575'.$session->ref_id);

        $this->withHeaders(['X-Signature' => $signature])
            ->postJson('/api/billing/wijayapay', [
                'status' => 'paid',
                'data' => ['ref_id' => $session->ref_id, 'trx_reference' => 'WPTRX1'],
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->assertSame(CheckoutSession::STATUS_PAID, $session->fresh()->status);
        $this->assertNotNull($session->fresh()->paid_at);

        // Entitlement now follows the paid subscription.
        $this->assertSame('studio', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));
        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $user->id,
            'provider' => WijayaPayCheckoutProvider::NAME,
            'plan' => 'studio',
            'status' => Subscription::STATUS_ACTIVE,
        ]);
    }

    public function test_a_callback_with_a_bad_signature_is_refused_and_changes_nothing(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $session = CheckoutSession::create([
            'user_id' => $user->id,
            'provider' => WijayaPayCheckoutProvider::NAME,
            'ref_id' => 'LNCR-studio-02H',
            'plan' => 'studio',
            'amount' => 150000,
            'status' => CheckoutSession::STATUS_PENDING,
        ]);

        $this->withHeaders(['X-Signature' => 'deadbeef'])
            ->postJson('/api/billing/wijayapay', ['status' => 'paid', 'data' => ['ref_id' => $session->ref_id]])
            ->assertStatus(401);

        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
        $this->assertSame('starter', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));
    }

    public function test_a_redelivered_paid_callback_is_idempotent(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $session = CheckoutSession::create([
            'user_id' => $user->id,
            'provider' => WijayaPayCheckoutProvider::NAME,
            'ref_id' => 'LNCR-studio-03H',
            'plan' => 'studio',
            'amount' => 150000,
            'status' => CheckoutSession::STATUS_PENDING,
        ]);

        $signature = md5('WP123'.'7575'.$session->ref_id);
        $payload = ['status' => 'paid', 'data' => ['ref_id' => $session->ref_id]];

        $this->withHeaders(['X-Signature' => $signature])->postJson('/api/billing/wijayapay', $payload)->assertOk();
        $this->withHeaders(['X-Signature' => $signature])->postJson('/api/billing/wijayapay', $payload)->assertOk();

        // One subscription event, not two.
        $this->assertSame(1, DB::table('subscription_events')->where('event_id', $session->ref_id)->count());
    }

    public function test_an_expired_callback_marks_the_session_expired_without_granting_a_plan(): void
    {
        $user = User::factory()->create(['plan' => 'starter']);
        $session = CheckoutSession::create([
            'user_id' => $user->id,
            'provider' => WijayaPayCheckoutProvider::NAME,
            'ref_id' => 'LNCR-studio-04H',
            'plan' => 'studio',
            'amount' => 150000,
            'status' => CheckoutSession::STATUS_PENDING,
        ]);

        $this->withHeaders(['X-Signature' => md5('WP123'.'7575'.$session->ref_id)])
            ->postJson('/api/billing/wijayapay', ['status' => 'expired', 'data' => ['ref_id' => $session->ref_id]])
            ->assertOk();

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
        $this->assertSame('starter', app(EntitlementResolver::class)->effectivePlanKey($user->fresh()));
    }

    public function test_the_pending_page_shows_payment_detail_only_to_its_owner(): void
    {
        $owner = User::factory()->create(['plan' => 'starter']);
        $session = CheckoutSession::create([
            'user_id' => $owner->id,
            'provider' => WijayaPayCheckoutProvider::NAME,
            'ref_id' => 'LNCR-studio-05H',
            'plan' => 'studio',
            'amount' => 150000,
            'status' => CheckoutSession::STATUS_PENDING,
            'payload' => ['payment_method' => 'QRIS', 'qr_string' => '0002010102'],
        ]);

        $this->actingAs($owner)
            ->get(route('plans.pending', $session))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('settings/plan-pending')
                ->where('session.qrString', '0002010102')
                ->where('session.status', 'pending'));

        // Another account must not see it, and must not learn it exists.
        $this->actingAs(User::factory()->create())->get(route('plans.pending', $session))->assertNotFound();
    }
}
