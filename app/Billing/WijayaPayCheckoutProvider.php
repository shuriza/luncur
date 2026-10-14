<?php

namespace App\Billing;

use App\Contracts\CheckoutProvider;
use App\Models\CheckoutSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * WijayaPay checkout: a QRIS/VA payment generated on demand.
 *
 * Unlike a hosted checkout page, WijayaPay returns the payment detail itself
 * (a QR string, a virtual account number), so there is nothing external to send
 * the browser to. The checkout therefore ends on a pending page in this
 * application that shows that detail, and the plan is activated by the
 * provider's callback — never by the browser returning.
 *
 * Signing follows the provider's documented scheme:
 * `X-Signature = md5(code_merchant.api_key.ref_id)`.
 */
class WijayaPayCheckoutProvider implements CheckoutProvider
{
    public const NAME = 'wijayapay';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Configured only when credentials exist *and* every purchasable plan has a
     * price. A provider that cannot state the amount would show a buy button
     * that cannot charge, so it reports itself unconfigured instead.
     */
    public function isConfigured(): bool
    {
        if ($this->codeMerchant() === '' || $this->apiKey() === '') {
            return false;
        }

        foreach ($this->purchasablePlans() as $plan) {
            if ($this->priceFor($plan) <= 0) {
                return false;
            }
        }

        return $this->purchasablePlans() !== [];
    }

    public function takesPayment(): bool
    {
        return true;
    }

    /**
     * Generate a payment for the requested plan.
     *
     * The `ref_id` is ours: it is recorded before the call, so the callback can
     * resolve it back to this account even if the request never returns.
     *
     * @return array{url: string, external_id: string}|null
     */
    public function startCheckout(User $user, string $plan): ?array
    {
        $price = $this->priceFor($plan);
        if ($price <= 0) {
            return null;
        }

        $refId = $this->makeRefId($plan);

        $session = CheckoutSession::create([
            'user_id' => $user->id,
            'provider' => self::NAME,
            'ref_id' => $refId,
            'plan' => $plan,
            'amount' => $price,
            'status' => CheckoutSession::STATUS_PENDING,
        ]);

        $response = Http::asForm()
            ->withHeaders(['X-Signature' => $this->signature($refId)])
            ->timeout(15)
            ->post($this->baseUrl().'/api/transaction/create', [
                'code_merchant' => $this->codeMerchant(),
                'api_key' => $this->apiKey(),
                'code_payment' => (string) config('luncur.wijayapay.code_payment', 'QRIS'),
                'ref_id' => $refId,
                'nominal' => $price,
                'callback_url' => route('api.billing.wijayapay'),
            ]);

        $body = $response->json();
        $data = is_array($body) && isset($body['data']) && is_array($body['data']) ? $body['data'] : null;

        if (! $response->successful() || ! is_array($body) || ($body['success'] ?? false) !== true || $data === null) {
            $session->forceFill(['status' => CheckoutSession::STATUS_EXPIRED])->save();

            return null;
        }

        $session->forceFill([
            'provider_reference' => isset($data['trx_reference']) ? (string) $data['trx_reference'] : null,
            'payload' => $data,
            'expires_at' => isset($data['expired']) ? $this->parseExpiry((string) $data['expired']) : null,
        ])->save();

        return [
            'url' => route('plans.pending', ['session' => $session->id]),
            'external_id' => $refId,
        ];
    }

    /**
     * The signature the provider expects on a request or callback.
     */
    public function signature(string $refId): string
    {
        return md5($this->codeMerchant().$this->apiKey().$refId);
    }

    /**
     * @return list<string>
     */
    private function purchasablePlans(): array
    {
        return array_keys(array_filter(
            (array) config('luncur.plan_prices', []),
            fn ($key): bool => is_string($key) && $key !== 'legacy',
            ARRAY_FILTER_USE_KEY,
        ));
    }

    private function priceFor(string $plan): int
    {
        return (int) (config('luncur.plan_prices.'.$plan) ?? 0);
    }

    private function makeRefId(string $plan): string
    {
        // Unique per attempt and resolvable back to the account, without
        // exposing the account id in a guessable sequence.
        return 'LNCR-'.$plan.'-'.Str::ulid();
    }

    private function parseExpiry(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function codeMerchant(): string
    {
        return (string) config('luncur.wijayapay.code_merchant', '');
    }

    private function apiKey(): string
    {
        return (string) config('luncur.wijayapay.api_key', '');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('luncur.wijayapay.base_url', 'https://gateway.wijayapay.com'), '/');
    }
}
