<?php

namespace App\Http\Controllers\Api;

use App\Billing\WijayaPayCheckoutProvider;
use App\Http\Controllers\Controller;
use App\Models\CheckoutSession;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * WijayaPay callback.
 *
 * The provider calls this when a payment changes status. It is the only place a
 * WijayaPay payment turns into entitlement, so it verifies the provider's
 * `X-Signature` (`md5(code_merchant.api_key.ref_id)`) before doing anything, and
 * resolves the `ref_id` through the session we recorded when the checkout
 * started — the callback never names an account itself.
 *
 * The provider requires `{"status": true}` in response, and retries until it
 * gets one; a redelivery is absorbed by the session's paid state and by the
 * event-id uniqueness in {@see SubscriptionService}.
 */
class WijayaPayWebhookController extends Controller
{
    public function __construct(
        private WijayaPayCheckoutProvider $provider,
        private SubscriptionService $subscriptions,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->json()->all();

        $refId = $this->extractRefId($payload);
        $status = is_string($payload['status'] ?? null) ? $payload['status'] : '';

        if ($refId === null) {
            return response()->json(['status' => false, 'message' => 'ref_id tidak ditemukan.'], 422);
        }

        // A wrong signature is a 401, not a silent accept: the provider's
        // secret is the only thing proving the callback is really theirs.
        if (! hash_equals($this->provider->signature($refId), (string) $request->header('X-Signature', ''))) {
            return response()->json(['status' => false, 'message' => 'Signature tidak valid.'], 401);
        }

        $session = CheckoutSession::query()
            ->where('provider', WijayaPayCheckoutProvider::NAME)
            ->where('ref_id', $refId)
            ->first();

        if ($session === null) {
            return response()->json(['status' => false, 'message' => 'Sesi checkout tidak ditemukan.'], 404);
        }

        if ($status === 'paid') {
            $this->applyPaid($session);
        } elseif ($status === 'expired') {
            $session->forceFill(['status' => CheckoutSession::STATUS_EXPIRED])->save();
        }

        // The provider only stops retrying on this exact shape.
        return response()->json(['status' => true]);
    }

    /**
     * Mark the session paid and hand the change to the subscription service.
     */
    private function applyPaid(CheckoutSession $session): void
    {
        // The event id is the reference, so a redelivery of the same payment is
        // the same event and is dropped by the subscription service.
        $this->subscriptions->applyEvent([
            'provider' => WijayaPayCheckoutProvider::NAME,
            'event_id' => $session->ref_id,
            'user_id' => $session->user_id,
            'subscription_id' => $session->provider_reference,
            'customer_id' => (string) $session->user_id,
            'plan' => $session->plan,
            'status' => 'active',
            'current_period_end' => null,
        ]);

        if ($session->paid_at === null) {
            $session->forceFill([
                'status' => CheckoutSession::STATUS_PAID,
                'paid_at' => Carbon::now(),
            ])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractRefId(array $payload): ?string
    {
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $refId = $data['ref_id'] ?? $payload['ref_id'] ?? null;

        return is_string($refId) && $refId !== '' ? $refId : null;
    }
}
