<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\Project;
use App\Models\User;
use App\Support\ActivityActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Visitor password for a published site.
 *
 * The hash lives on the project, not on a release: changing it takes effect
 * immediately and does not publish a new revision. The unlock cookie is
 * host-only and left unencrypted, because the custom-domain router reads it
 * before the cookie encrypter runs. A custom domain and the application origin
 * therefore do not share an unlock. Sandboxed documents load assets with
 * short-lived access to their own revision, independently of browser cookies.
 */
class SitePasswordService
{
    public const COOKIE = 'luncur_site_access';

    public const MAX_PASSWORD_BYTES = 72;

    public const UNLOCK_SEGMENT = '__luncur/unlock';

    private const ATTEMPTS = 8;

    private const DECAY_SECONDS = 60;

    private const TICKET_MINUTES = 30;

    private const ACCESS_DAYS = 14;

    private const ASSET_SECONDS = 21600;

    public function grant(Project $project, User $actor, string $password): void
    {
        $replacing = $project->hasSitePassword();
        $project->forceFill(['site_password' => Hash::make($password)])->save();

        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => $replacing ? ActivityActions::SITE_PASSWORD_REPLACED : ActivityActions::SITE_PASSWORD_ENABLED,
            'details' => [],
        ]);
    }

    public function revoke(Project $project, User $actor): void
    {
        if (! $project->hasSitePassword()) {
            return;
        }

        $project->forceFill(['site_password' => null])->save();

        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => ActivityActions::SITE_PASSWORD_CLEARED,
            'details' => [],
        ]);
    }

    public function isUnlockPath(?string $path): bool
    {
        return trim(str_replace('\\', '/', (string) $path), '/') === self::UNLOCK_SEGMENT;
    }

    public function unlocked(Request $request, Project $project): bool
    {
        if (! $project->hasSitePassword()) {
            return true;
        }

        $entries = $this->entries($request->cookie(self::COOKIE));

        return $this->validToken($project, 'visitor:'.$request->getHost(), $entries[$project->id] ?? '');
    }

    public function gate(Request $request, Project $project, ?string $returnPath, bool $customHost): Response
    {
        return $this->form($request, $project, $customHost, $this->returnPath($returnPath), null, 401);
    }

    public function consume(Request $request, Project $project, bool $customHost): Response|RedirectResponse
    {
        if (! $project->hasSitePassword() || ! $project->isPubliclyServable()) {
            abort(404);
        }

        $next = $this->returnPath($request->input('next'));

        $ticket = $request->input('ticket');
        if (! is_string($ticket) || ! $this->validToken($project, 'form:'.$request->getHost(), $ticket)) {
            return $this->form($request, $project, $customHost, $next, 'Formulir kedaluwarsa. Muat ulang halaman, lalu coba lagi.', 401);
        }

        $key = $this->throttleKey($request, $project);
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            return $this->form($request, $project, $customHost, $next, 'Terlalu banyak percobaan. Tunggu sebentar, lalu coba lagi.', 429);
        }

        $password = $request->input('password');
        if (! is_string($password) || $password === '' || strlen($password) > self::MAX_PASSWORD_BYTES
            || str_contains($password, "\0") || ! Hash::check($password, (string) $project->site_password)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);

            return $this->form($request, $project, $customHost, $next, 'Kata sandi salah.', 401);
        }

        RateLimiter::clear($key);

        $path = $customHost ? $next : '/s/'.rawurlencode($project->slug).$next;
        $response = new RedirectResponse($request->getSchemeAndHttpHost().$path, 303);
        $response->headers->set('Cache-Control', 'no-store, private');
        $this->remember($response, $request, $project);

        return $response;
    }

    private function remember(RedirectResponse $response, Request $request, Project $project): void
    {
        $expires = now()->addDays(self::ACCESS_DAYS);
        $entries = $this->entries($request->cookie(self::COOKIE));
        unset($entries[$project->id]);
        $entries[$project->id] = $this->token($project, 'visitor:'.$request->getHost(), $expires->getTimestamp());
        if (count($entries) > 20) {
            $entries = array_slice($entries, -20, null, true);
        }

        $response->headers->setCookie(Cookie::create(
            self::COOKIE,
            implode(',', array_map(
                static fn (string $id, string $verifier): string => $id.'.'.$verifier,
                array_keys($entries),
                $entries,
            )),
            $expires,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    public function harden(BaseResponse $response): void
    {
        $response->headers->set('Cache-Control', 'private, no-store');
    }

    public function assetToken(Project $project, string $deploymentId): string
    {
        return $this->token($project, 'assets:'.$deploymentId, now()->addSeconds(self::ASSET_SECONDS)->getTimestamp());
    }

    public function allowsAssets(Project $project, string $deploymentId, string $token): bool
    {
        return $project->hasSitePassword() && $this->validToken($project, 'assets:'.$deploymentId, $token);
    }

    private function form(Request $request, Project $project, bool $customHost, string $next, ?string $error, int $status): Response
    {
        return response()
            ->view('sites.password', [
                'projectName' => $project->name,
                'action' => $customHost
                    ? '/'.self::UNLOCK_SEGMENT
                    : route('sites.unlock', $project->slug, false),
                'next' => $next,
                'ticket' => $this->token($project, 'form:'.$request->getHost(), now()->addMinutes(self::TICKET_MINUTES)->getTimestamp()),
                'error' => $error,
            ], $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex');
    }

    private function token(Project $project, string $scope, int $expiry): string
    {
        $payload = implode('|', [$scope, $project->id, $expiry, $project->site_password]);

        return $expiry.'.'.hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function validToken(Project $project, string $scope, string $token): bool
    {
        $expiry = (int) explode('.', $token, 2)[0];

        return $expiry > now()->getTimestamp() && hash_equals($this->token($project, $scope, $expiry), $token);
    }

    /**
     * @return array<string, string>
     */
    private function entries(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $entries = [];
        foreach (explode(',', $raw) as $entry) {
            [$id, $verifier] = array_pad(explode('.', $entry, 2), 2, '');
            if (preg_match('/^[a-z0-9]{26}$/iD', $id) && preg_match('/^\d{10}\.[a-f0-9]{64}$/D', $verifier)) {
                $entries[$id] = $verifier;
            }
        }

        return $entries;
    }

    private function throttleKey(Request $request, Project $project): string
    {
        return 'site-password:'.$project->id.'|'.$request->ip();
    }

    private function returnPath(mixed $path): string
    {
        if (! is_string($path)) {
            return '/';
        }

        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || $path === '/') {
            return '/';
        }

        $path = '/'.ltrim($path, '/');
        if ($this->isUnlockPath($path)) {
            return '/';
        }

        if (str_contains($path, '//') || str_contains($path, '..') || str_contains($path, ':') || str_contains($path, '?') || str_contains($path, '#')) {
            return '/';
        }

        if (preg_match('#\A/[^\s\\\\]*\z#u', $path) !== 1) {
            return '/';
        }

        return $path;
    }
}
