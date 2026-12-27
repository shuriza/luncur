<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnsureVerifiedWhenRequired;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ServeVerifiedCustomDomain;
use App\Services\SitePasswordService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'api.token' => AuthenticateApiToken::class,
            // `verified` is aliased so the check can be switched off where mail
            // cannot be delivered; see the middleware for the reasoning.
            'verified' => EnsureVerifiedWhenRequired::class,
        ]);

        /*
         * The API limiter must count the authenticated token, not the address.
         *
         * `throttle` keys its bucket on the resolved user and falls back to the
         * caller's IP, so a limiter that runs before `api.token` lets anonymous
         * traffic on a pipeline's address spend the pipeline's quota. Route
         * middleware is re-ordered by this priority list, which is why the
         * ordering has to be declared here rather than in the route file.
         */
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: AuthenticateApiToken::class,
        );

        /** The custom-domain router checks signed visitor cookies before the cookie encrypter runs. */
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', SitePasswordService::COOKIE]);
        $middleware->trimStrings(except: [
            fn (Request $request) => $request->is('projects/*/files', 'projects/*/files/*'),
        ]);

        /*
         * Three prepended middleware, outermost first:
         *
         * AddSecurityHeaders runs last so it covers every response that leaves
         * the application — including ones produced by an exception handler or
         * by the host router below.
         *
         * The custom-domain router reads the request host, so it must run after
         * the forwarded headers have been trusted. Prepended on its own it ran
         * before TrustProxies, which meant a request forwarded by a real proxy
         * was seen with the proxy's host and no custom domain ever resolved.
         * Keeping TrustProxies ahead of it lets the host router still run
         * before everything else.
         */
        $middleware->prepend([AddSecurityHeaders::class, TrustProxies::class, ServeVerifiedCustomDomain::class]);
        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => 'Data request tidak valid.',
                'error' => 'validation_error',
                'status' => 422,
                'errors' => $exception->errors(),
            ], 422);
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*') || $exception instanceof HttpResponseException || $exception instanceof ValidationException) {
                return null;
            }

            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
            $message = $status >= 500 ? 'Terjadi kesalahan pada server.' : ($exception->getMessage() ?: 'Request ditolak.');

            return response()->json([
                'message' => $message,
                'error' => $status >= 500 ? 'server_error' : 'request_error',
                'status' => $status,
            ], $status);
        });
    })->create();
