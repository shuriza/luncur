<?php

namespace App\Services;

use App\Jobs\SendDeploymentWebhook;
use App\Models\Deployment;
use App\Models\Project;
use Illuminate\Validation\ValidationException;

/**
 * Registration and dispatch of outbound deployment webhooks.
 *
 * The URL is validated at registration and re-checked at send time. The send
 * check is the one that matters for SSRF: DNS can change between the two, so
 * "safe when saved" is not the same as "safe now".
 */
class DeploymentWebhookService
{
    public const ALLOWED_SCHEMES = ['http', 'https'];

    /**
     * @param  (callable(string): list<string>)|null  $resolver  Overrides DNS
     *                                                           resolution; tests use it to avoid depending on the network.
     */
    public function __construct(private $resolver = null) {}

    /**
     * Validate and store a callback URL, minting a signing secret on first set.
     */
    public function register(Project $project, ?string $url): void
    {
        $url = trim((string) $url);

        if ($url === '') {
            $project->forceFill(['webhook_url' => null, 'webhook_secret' => null])->save();

            return;
        }

        $this->assertDeliverable($url);

        $project->forceFill([
            'webhook_url' => $url,
            // Keep the existing secret so an edit does not silently break the
            // consumer's verification; generate one on first registration.
            'webhook_secret' => $project->webhook_secret ?: bin2hex(random_bytes(32)),
        ])->save();
    }

    public function rotateSecret(Project $project): string
    {
        $secret = bin2hex(random_bytes(32));
        $project->forceFill(['webhook_secret' => $secret])->save();

        return $secret;
    }

    public function dispatch(Deployment $deployment): void
    {
        // Read the project fresh rather than through the deployment's cached
        // relation: the callback URL may have been set after that relation was
        // loaded, and a stale empty value would silently skip the delivery.
        $project = Project::find($deployment->project_id);

        if (! $project instanceof Project || (string) $project->webhook_url === '') {
            return;
        }

        SendDeploymentWebhook::dispatch($deployment->id);
    }

    /**
     * Refuse a URL the server must not call: anything that is not http(s), and
     * anything that resolves to a private, loopback, or link-local address —
     * otherwise a project could make the application probe its own network.
     */
    public function assertDeliverable(string $url): void
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw ValidationException::withMessages(['webhook_url' => 'URL webhook tidak valid.']);
        }

        if (! in_array(strtolower($parts['scheme']), self::ALLOWED_SCHEMES, true)) {
            throw ValidationException::withMessages(['webhook_url' => 'URL webhook harus http atau https.']);
        }

        $host = $this->normalizeHost($parts['host']);

        /*
         * An address written in an alternative IPv4 encoding (`2130706433`,
         * `0x7f000001`, `0177.0.0.1`, `127.1`) is an address, not a hostname.
         * Treated as a name it fails to resolve and is rejected here, but the
         * HTTP client would still interpret it as 127.0.0.1 — so it is
         * resolved as an address and checked on its own.
         */
        $literal = $this->literalIpv4($host);

        if ($literal !== null) {
            if (! $this->isPublicAddress($literal)) {
                throw ValidationException::withMessages([
                    'webhook_url' => 'URL webhook tidak boleh mengarah ke alamat internal atau lokal.',
                ]);
            }

            return;
        }

        $addresses = $this->resolve($host);

        if ($addresses === []) {
            throw ValidationException::withMessages(['webhook_url' => 'Host webhook tidak dapat diresolusi.']);
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                throw ValidationException::withMessages([
                    'webhook_url' => 'URL webhook tidak boleh mengarah ke alamat internal atau lokal.',
                ]);
            }
        }
    }

    /**
     * IPv6 hosts arrive from `parse_url()` wrapped in brackets.
     */
    private function normalizeHost(string $host): string
    {
        return trim($host, '[]');
    }

    /**
     * Resolve a host written as an IPv4 address in any accepted form, or null
     * when it is an ordinary hostname.
     */
    private function literalIpv4(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }

        // A single integer, decimal or hexadecimal.
        if (preg_match('/^0x[0-9a-f]+$/i', $host) === 1) {
            return $this->longToIpv4((int) hexdec($host));
        }

        if (preg_match('/^\d+$/', $host) === 1) {
            return $this->longToIpv4((int) $host);
        }

        // Dotted forms where each part may be decimal, octal, or hexadecimal.
        // Only `127.0.0.1` (four single-byte parts) is accepted; the looser
        // `127.1` / `0x7f.1` shorthands are deliberately refused rather than
        // guessed at.
        $parts = explode('.', $host);

        if (count($parts) !== 4) {
            return null;
        }

        $value = 0;
        foreach ($parts as $part) {
            $byte = $this->parseIpv4Part($part);

            if ($byte === null || $byte > 0xFF) {
                return null;
            }

            $value = ($value << 8) | $byte;
        }

        return $this->longToIpv4($value);
    }

    private function parseIpv4Part(string $part): ?int
    {
        if ($part === '') {
            return null;
        }

        if (preg_match('/^0x[0-9a-f]+$/i', $part) === 1) {
            return (int) hexdec($part);
        }

        if (preg_match('/^0[0-7]+$/', $part) === 1) {
            return (int) octdec($part);
        }

        if (preg_match('/^\d+$/', $part) === 1) {
            return (int) $part;
        }

        return null;
    }

    private function longToIpv4(int $value): ?string
    {
        if ($value < 0 || $value > 0xFFFFFFFF) {
            return null;
        }

        $ip = long2ip($value);

        return $ip === false ? null : $ip;
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        // A literal IP needs no lookup.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $records = $this->resolver !== null
            ? ($this->resolver)($host)
            : $this->resolveFromDns($host);

        return $records;
    }

    /**
     * @return list<string>
     */
    private function resolveFromDns(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if ($records === false) {
            return [];
        }

        $addresses = [];
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $addresses[] = $record['ip'];
            }
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    private function isPublicAddress(string $address): bool
    {
        /*
         * An IPv4-mapped (`::ffff:127.0.0.1`) or IPv4-compatible (`::127.0.0.1`)
         * IPv6 address embeds an IPv4 address that `FILTER_FLAG_NO_PRIV_RANGE`
         * does not see — `::ffff:127.0.0.1` is reported as public. Unwrap the
         * embedded address and judge that instead.
         */
        $embedded = $this->embeddedIpv4($address);
        if ($embedded !== null) {
            return $this->isPublicAddress($embedded);
        }

        // Rejects loopback, private, and link-local ranges for both families.
        return filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    /**
     * The IPv4 address inside an IPv4-mapped or IPv4-compatible IPv6 address,
     * or null when the address is not one of those forms.
     */
    private function embeddedIpv4(string $address): ?string
    {
        $packed = @inet_pton($address);

        // 16 bytes means IPv6; 4 bytes is already IPv4.
        if ($packed === false || strlen($packed) !== 16) {
            return null;
        }

        $firstTwelve = substr($packed, 0, 12);

        // All-zero prefix: IPv4-compatible. `::ffff:` prefix: IPv4-mapped.
        if ($firstTwelve !== str_repeat("\x00", 12) && $firstTwelve !== str_repeat("\x00", 10)."\xff\xff") {
            return null;
        }

        $ipv4 = inet_ntop(substr($packed, 12, 4));

        return $ipv4 === false ? null : $ipv4;
    }
}
