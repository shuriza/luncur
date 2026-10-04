<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
                // Whether to offer the operator entry point. The route is
                // already gated server-side; this only decides whether the UI
                // links to it, so an ordinary account never sees a door it
                // cannot open.
                'canOperate' => $request->user() !== null && Gate::allows('operate'),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                // Several controllers report a refusal with `error`; without it
                // shared here, the message is written to the session and never
                // shown, so the action looks like it silently did nothing.
                'error' => fn () => $request->session()->get('error'),
                'shareUrl' => fn () => $request->session()->get('shareUrl'),

            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
