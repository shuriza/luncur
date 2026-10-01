<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Billing webhook boundary.
 *
 * This is the only unauthenticated, state-changing endpoint that can grant a
 * plan, so it is guarded by a shared-secret HMAC over the raw body rather than
 * a session or bearer token: the caller is a payment provider, not a user.
 *
 * The application does not parse provider-specific payloads. An integration
 * translates its provider's event into this neutral shape and signs it; the
 * domain model stays free of any one provider.
 *
 * Signature verification and idempotency are both required:
 *  - the signature proves the request is from the integration, so a caller
 *    cannot grant itself a plan;
 *  - the idempotency key inside the payload makes a redelivery a no-op.
 */
class BillingWebhookController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions) {}

    public function handle(Request $request): JsonResponse
    {
        $secret = (string) config('luncur.billing_webhook_secret');

        // No secret configured means the feature is off. Refusing is the only
        // safe default: accepting unsigned events would let anyone set a plan.
        if ($secret === '') {
            return response()->json([
                'message' => 'Webhook billing belum dikonfigurasi.',
                'error' => 'request_error',
                'status' => 503,
            ], 503);
        }

        $body = $request->getContent();
        if (! $this->signatureIsValid($request, $body, $secret)) {
            return response()->json([
                'message' => 'Tanda tangan webhook tidak valid.',
                'error' => 'request_error',
                'status' => 401,
            ], 401);
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['payload' => 'Body webhook bukan JSON objek.']);
        }

        $validated = Validator::make($payload, [
            'provider' => ['required', 'string', 'max:32'],
            'event_id' => ['required', 'string', 'max:191'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'subscription_id' => ['nullable', 'string', 'max:191'],
            'customer_id' => ['nullable', 'string', 'max:191'],
            'plan' => ['required', 'string', 'in:'.implode(',', array_keys((array) config('luncur.plans', [])))],
            'status' => ['required', 'string', 'in:active,past_due,canceled'],
            'current_period_end' => ['nullable', 'date'],
        ])->validate();

        // Rebuilt explicitly so the service receives a value whose types are
        // known, not the raw validated array PHPStan can only see as `mixed`.
        $applied = $this->subscriptions->applyEvent([
            'provider' => (string) $validated['provider'],
            'event_id' => (string) $validated['event_id'],
            'user_id' => (int) $validated['user_id'],
            'subscription_id' => isset($validated['subscription_id']) ? (string) $validated['subscription_id'] : null,
            'customer_id' => isset($validated['customer_id']) ? (string) $validated['customer_id'] : null,
            'plan' => (string) $validated['plan'],
            'status' => (string) $validated['status'],
            'current_period_end' => isset($validated['current_period_end']) ? (string) $validated['current_period_end'] : null,
        ]);

        // A duplicate is not an error: the provider is told the event was
        // accepted, so it stops retrying a delivery that was already applied.
        return response()->json([
            'applied' => $applied,
            'status' => $applied ? 'processed' : 'duplicate',
        ]);
    }

    private function signatureIsValid(Request $request, string $body, string $secret): bool
    {
        $header = (string) $request->header('X-Luncur-Signature', '');
        $provided = str_starts_with($header, 'sha256=') ? substr($header, 7) : $header;

        if ($provided === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $body, $secret);

        // Constant-time comparison so a partial match cannot be probed.
        return hash_equals($expected, $provided);
    }
}
