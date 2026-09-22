<?php

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\EnsureEmailIsVerified;

/**
 * Email verification that can be switched off.
 *
 * Verification only makes sense where mail actually leaves the machine. On a
 * local install the mailer writes to the log, so a verification link cannot be
 * delivered and enforcing the check would lock every account out of its own
 * projects. `luncur.require_email_verification` decides; production defaults it
 * on, and `luncur:doctor` reports when it is off.
 */
class EnsureVerifiedWhenRequired extends EnsureEmailIsVerified
{
    public function handle($request, \Closure $next, $redirectToRoute = null): mixed
    {
        if (! config('luncur.require_email_verification')) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
