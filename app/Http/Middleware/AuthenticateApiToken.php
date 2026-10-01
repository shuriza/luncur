<?php

namespace App\Http\Middleware;

use App\Services\ProjectAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication for the deployment API.
 *
 * Tokens are looked up by hash and must still be unexpired and unrevoked. The
 * resolved token is exposed to the controller so it can enforce its scopes.
 */
class AuthenticateApiToken
{
    public function __construct(private ProjectAccessService $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->header('Authorization', '');
        $plaintext = str_starts_with($header, 'Bearer ') ? substr($header, 7) : null;

        if ($plaintext === null || $plaintext === '') {
            return response()->json([
                'message' => 'Token API diperlukan.',
                'error' => 'request_error',
                'status' => 401,
            ], 401);
        }

        $token = $this->access->resolveToken($plaintext);
        if ($token === null) {
            return response()->json([
                'message' => 'Token tidak valid, kedaluwarsa, atau sudah dicabut.',
                'error' => 'request_error',
                'status' => 401,
            ], 401);
        }

        $request->attributes->set('api_token', $token);
        $request->setUserResolver(fn () => $token->user);

        return $next($request);
    }
}
