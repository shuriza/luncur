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

        $host = $parts['host'];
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
        // Rejects loopback, private, and link-local ranges for both families.
        return filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }
}
