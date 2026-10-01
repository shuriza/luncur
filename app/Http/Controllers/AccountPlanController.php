<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountPlanService;
use App\Services\EntitlementResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AccountPlanController extends Controller
{
    public function index(Request $request): Response
    {
        $plans = collect((array) config('luncur.plans', []))->map(fn (array $plan, string $key): array => [
            'id' => $key,
            ...$plan,
            'collaboration' => (bool) ($plan['collaboration'] ?? false),
            'managedBilling' => false,
            'changeableByCustomer' => false,
        ])->values();

        $user = $request->user();
        $resolver = app(EntitlementResolver::class);

        return Inertia::render('settings/plans', [
            'currentPlan' => $resolver->effectivePlanKey($user),
            'assignedPlan' => $resolver->assignedPlanKey($user),
            'paymentStatus' => $resolver->paymentStatus($user),
            'plans' => $plans,
            'paymentProvider' => null,
            'billingNotice' => 'Peningkatan atau pembatalan paket belum tersedia: instalasi ini belum dikonfigurasi dengan penyedia pembayaran.',
        ]);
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
