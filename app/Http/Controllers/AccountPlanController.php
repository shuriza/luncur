<?php

namespace App\Http\Controllers;

use App\Billing\CheckoutProviderManager;
use App\Contracts\CheckoutProvider;
use App\Models\CheckoutSession;
use App\Models\User;
use App\Services\AccountPlanService;
use App\Services\EntitlementResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AccountPlanController extends Controller
{
    public function __construct(private CheckoutProviderManager $checkout) {}

    public function index(Request $request): Response
    {
        $provider = $this->checkout->driver();
        $configured = $provider->isConfigured();

        $plans = collect((array) config('luncur.plans', []))->map(fn (array $plan, string $key): array => [
            'id' => $key,
            ...$plan,
            'collaboration' => (bool) ($plan['collaboration'] ?? false),
            // A plan a customer may move to. `legacy` is a grandfather tier for
            // existing accounts, not something anyone can buy, and the plan in
            // force is not an upgrade target.
            'purchasable' => $configured && $key !== 'legacy',
        ])->values();

        $user = $request->user();
        $resolver = app(EntitlementResolver::class);
        $currentPlan = $resolver->effectivePlanKey($user);

        return Inertia::render('settings/plans', [
            'currentPlan' => $currentPlan,
            'assignedPlan' => $resolver->assignedPlanKey($user),
            'paymentStatus' => $resolver->paymentStatus($user),
            'plans' => $plans->map(fn (array $plan): array => [
                ...$plan,
                // The plan in force is not something to buy again.
                'purchasable' => $plan['purchasable'] && $plan['id'] !== $currentPlan,
            ]),
            'billing' => [
                'provider' => $configured ? $provider->name() : null,
                'configured' => $configured,
                'takesPayment' => $provider->takesPayment(),
                'notice' => $this->billingNotice($provider),
            ],
        ]);
    }

    /**
     * Start a plan change through the configured checkout provider.
     *
     * The provider decides where the browser goes next. For a provider that
     * takes money that is an external checkout page; for the manual provider it
     * is this page again, with the request recorded.
     */
    public function checkout(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'plan' => ['required', 'string', Rule::in(array_keys((array) config('luncur.plans', [])))],
        ]);

        $user = $request->user();
        $plan = $validated['plan'];
        $provider = $this->checkout->driver();

        if (! $provider->isConfigured()) {
            return back()->with('error', 'Penyedia pembayaran belum dikonfigurasi pada instalasi ini.');
        }

        // `legacy` is a grandfather tier for accounts that predate plan
        // enforcement. It is never a destination.
        if ($plan === 'legacy') {
            return back()->with('error', 'Paket Legacy tidak dapat dipilih.');
        }

        if ($plan === app(EntitlementResolver::class)->effectivePlanKey($user)) {
            return back()->with('error', 'Paket itu sudah aktif pada akun Anda.');
        }

        $checkout = $provider->startCheckout($user, $plan);

        if ($checkout === null) {
            return back()->with('error', 'Permintaan perubahan paket tidak dapat dimulai.');
        }

        return redirect()->away($checkout['url'])->with(
            'success',
            $provider->takesPayment()
                ? 'Lanjutkan pembayaran untuk mengaktifkan paket '.$plan.'.'
                : 'Permintaan perubahan paket dikirim. Operator akan meninjaunya.',
        );
    }

    /**
     * Show the payment detail for a checkout the provider generated.
     *
     * WijayaPay returns the QR/VA itself rather than hosting a page, so this is
     * where the customer scans or copies it. The plan is not active yet: only
     * the provider's callback activates it.
     */
    public function pending(Request $request, CheckoutSession $session): Response|RedirectResponse
    {
        abort_unless($session->user_id === $request->user()->id, 404);

        // Once the callback has confirmed payment there is nothing to wait for.
        if ($session->status === CheckoutSession::STATUS_PAID) {
            return redirect()->route('plans.index')->with('success', 'Pembayaran diterima. Paket Anda sudah aktif.');
        }

        $payload = $session->payload ?? [];

        return Inertia::render('settings/plan-pending', [
            'session' => [
                'id' => $session->id,
                'plan' => $session->plan,
                'amount' => $session->amount,
                'status' => $session->status,
                'paymentMethod' => $payload['payment_method'] ?? null,
                'qrString' => $payload['qr_string'] ?? null,
                'qrImage' => $payload['qr_image'] ?? null,
                'virtualAccount' => $payload['virtual_account'] ?? $payload['va_number'] ?? null,
                'reference' => $session->provider_reference,
                'expiresAt' => $session->expires_at?->toIso8601String(),
                'tutorial' => $payload['tutorial_pembayaran'] ?? null,
            ],
            // Polling target: the callback flips this to `paid`.
            'statusUrl' => route('plans.pending.status', ['session' => $session->id]),
        ]);
    }

    /**
     * Lightweight status for the pending page's poll.
     */
    public function pendingStatus(Request $request, CheckoutSession $session): JsonResponse
    {
        abort_unless($session->user_id === $request->user()->id, 404);

        return response()->json(['status' => $session->status]);
    }

    private function billingNotice(CheckoutProvider $provider): string
    {
        if (! $provider->isConfigured()) {
            return 'Peningkatan atau pembatalan paket belum tersedia: instalasi ini belum dikonfigurasi dengan penyedia pembayaran.';
        }

        if (! $provider->takesPayment()) {
            return 'Pembayaran otomatis belum dikonfigurasi. Memilih paket akan mengirim permintaan perubahan ke operator, tanpa transaksi apa pun.';
        }

        return 'Paket diaktifkan setelah pembayaran dikonfirmasi penyedia.';
    }

    public function change(Request $request, User $user, AccountPlanService $plans): RedirectResponse
    {
        Gate::authorize('operate');
        $validated = $request->validate([
            'plan' => ['required', 'string', Rule::in(array_keys((array) config('luncur.plans', [])))],
        ]);

        $changed = $plans->assign($request->user(), $user, $validated['plan']);
        $message = $changed
            ? 'Paket '.$plans->definition($user)['label'].' diterapkan pada akun '.$user->email.'.'
            : 'Paket akun '.$user->email.' tidak berubah.';

        return back()->with('success', $message);
    }

    public function setOverride(Request $request, User $user, AccountPlanService $plans): RedirectResponse
    {
        Gate::authorize('operate');
        $validated = $request->validate([
            'plan' => ['required', 'string', Rule::in(array_keys((array) config('luncur.plans', [])))],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $changed = $plans->setOverride($request->user(), $user, $validated['plan'], $validated['reason']);

        return back()->with(
            'success',
            $changed
                ? 'Override entitlement diterapkan pada akun '.$user->email.'.'
                : 'Override entitlement akun '.$user->email.' tidak berubah.',
        );
    }

    public function clearOverride(Request $request, User $user, AccountPlanService $plans): RedirectResponse
    {
        Gate::authorize('operate');

        $cleared = $plans->clearOverride($request->user(), $user);

        return back()->with(
            'success',
            $cleared
                ? 'Override entitlement akun '.$user->email.' dibatalkan.'
                : 'Akun '.$user->email.' tidak memiliki override.',
        );
    }
}
