<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountPlanService;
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
            'managedBilling' => false,
            'changeableByCustomer' => false,
        ])->values();

        return Inertia::render('settings/plans', [
            'currentPlan' => $request->user()->plan,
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
}
