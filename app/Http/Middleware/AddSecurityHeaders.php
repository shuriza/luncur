<?php

namespace App\Http\Middleware;

use App\Services\SiteResponseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds defence-in-depth headers to application responses.
 *
 * Served content is deliberately skipped: it carries its own sandbox policy
 * from {@see SiteResponseService}, and the application policy
 * below would either duplicate it or, worse, add `X-Frame-Options: SAMEORIGIN`
 * that forbids the preview from embedding it.
 */
class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->isServedContent($response)) {
            return $response;
        }

        foreach ($this->headers($request) as $name => $value) {
            // A controller that set a header on purpose keeps it.
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /**
     * Served content marks itself with {@see SiteResponseService::CONTENT_MARKER_HEADER}.
     * That explicit marker is how this middleware tells content apart from
     * application responses — including a redirect out of content, which is
     * still content and must keep the ability to be framed by the preview.
     */
    private function isServedContent(Response $response): bool
    {
        return $response->headers->get(SiteResponseService::CONTENT_MARKER_HEADER) === SiteResponseService::CONTENT_MARKER;
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        $headers = [
            'Content-Security-Policy' => $this->contentSecurityPolicy(),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];

        // HSTS is only meaningful, and only safe, over TLS. Sending it on a
        // plain-HTTP origin would pin a scheme that does not exist yet.
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        return $headers;
    }

    private function contentSecurityPolicy(): string
    {
        $appOrigin = rtrim((string) config('app.url'), '/');
        $contentOrigin = rtrim((string) config('luncur.content_origin', ''), '/');

        // The preview embeds served content in a frame. On the same origin
        // `'self'` covers it; on a separate origin that origin must be named,
        // or the frame is refused and the preview shows an empty box.
        $frameSrc = "'self'";
        if ($contentOrigin !== '' && $contentOrigin !== $appOrigin) {
            $frameSrc .= ' '.$contentOrigin;
        }

        $scriptSrc = "'self' 'unsafe-inline'";
        $connectSrc = "'self'";

        if (app()->environment('local')) {
            // The Vite dev server runs on its own origin and keeps a websocket
            // open for hot reload; without these the UI cannot load in dev.
            $dev = 'http://localhost:* http://127.0.0.1:* ws://localhost:* ws://127.0.0.1:*';
            $scriptSrc .= ' '.$dev;
            $connectSrc .= ' '.$dev;
        }

        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'self'",
            "frame-src {$frameSrc}",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "style-src 'self' 'unsafe-inline'",
            "script-src {$scriptSrc}",
            "connect-src {$connectSrc}",
        ]);
    }
}
