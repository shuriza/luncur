<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Active session management.
 *
 * The application stores sessions in the database, so a session is a row. A
 * user can see where their account is signed in and end any session that is not
 * the one making the request. Deleting the row is what ends it: the session
 * handler finds no payload on the next request and the visitor is anonymous.
 */
class SessionController extends Controller
{
    public function edit(Request $request): Response
    {
        /*
         * The list is read from the session table, so it is only meaningful for
         * a driver that actually stores sessions there. Under another driver
         * the page would show an empty list and the buttons would silently do
         * nothing, so say so instead of pretending.
         */
        if (config('session.driver') !== 'database') {
            return Inertia::render('settings/sessions', [
                'sessions' => [],
                'supported' => false,
            ]);
        }

        $current = $request->session()->getId();

        $sessions = DB::table('sessions')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_activity')
            ->get()
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'isCurrent' => (string) $row->id === $current,
                'ipAddress' => $row->ip_address,
                'device' => $this->device((string) ($row->user_agent ?? '')),
                'lastActiveAt' => Carbon::createFromTimestamp((int) $row->last_activity)->toIso8601String(),
            ])
            ->values()
            ->all();

        return Inertia::render('settings/sessions', [
            'sessions' => $sessions,
            'supported' => true,
        ]);
    }

    public function destroy(Request $request, string $session): RedirectResponse
    {
        // Ending the session you are using is what the sign-out button is for;
        // doing it through this endpoint would leave a confusing dead request.
        abort_if($session === $request->session()->getId(), 403);

        $existing = DB::table('sessions')->where('id', $session)->first();

        // A session that exists but belongs to somebody else is a forbidden
        // request, not a missing one — the two must not look alike.
        if ($existing !== null && (int) $existing->user_id !== $request->user()->id) {
            abort(403);
        }

        $deleted = DB::table('sessions')
            ->where('id', $session)
            ->where('user_id', $request->user()->id)
            ->delete();

        return back()->with(
            $deleted === 1 ? 'success' : 'error',
            $deleted === 1 ? 'Sesi diakhiri.' : 'Sesi tidak ditemukan.',
        );
    }

    public function destroyOthers(Request $request): RedirectResponse
    {
        $deleted = DB::table('sessions')
            ->where('user_id', $request->user()->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();

        return back()->with('success', "{$deleted} sesi lain diakhiri.");
    }

    /**
     * A coarse, honest label. The user agent is not a reliable device list, so
     * this only separates the common families and never claims more precision.
     */
    private function device(string $userAgent): string
    {
        $value = strtolower($userAgent);

        $platform = match (true) {
            str_contains($value, 'android') => 'Android',
            str_contains($value, 'iphone'), str_contains($value, 'ipad') => 'iOS',
            str_contains($value, 'windows') => 'Windows',
            str_contains($value, 'mac os'), str_contains($value, 'macintosh') => 'macOS',
            str_contains($value, 'linux') => 'Linux',
            default => 'Perangkat tidak dikenal',
        };

        $browser = match (true) {
            str_contains($value, 'edg/') => 'Edge',
            str_contains($value, 'opr/'), str_contains($value, 'opera') => 'Opera',
            str_contains($value, 'firefox') => 'Firefox',
            str_contains($value, 'chrome'), str_contains($value, 'chromium') => 'Chrome',
            str_contains($value, 'safari') => 'Safari',
            default => null,
        };

        return $browser === null ? $platform : "{$platform} · {$browser}";
    }
}
