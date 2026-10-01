<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Addresses of the reverse proxy (or load balancer) in front of the
    | application. Only requests whose `REMOTE_ADDR` is listed here may set the
    | forwarded headers that move the request host, scheme, port, and prefix.
    |
    | This is left empty by default, which trusts nothing: a client that sends
    | its own `X-Forwarded-Host` must not be able to change the canonical URL or
    | resolve a custom domain it does not own. Behind a real proxy, set
    | `LUNCUR_TRUSTED_PROXIES` to that proxy's address — or `*` only when the
    | proxy is the sole way in and the upstream address is fixed.
    */
    'proxies' => (static function (): array|string|null {
        $value = trim((string) env('LUNCUR_TRUSTED_PROXIES', ''));

        if ($value === '') {
            return null;
        }

        if ($value === '*') {
            return '*';
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            fn (string $ip): bool => $ip !== '',
        ));
    })(),
];
