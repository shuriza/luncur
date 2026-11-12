<?php

namespace App\Services;

use App\Jobs\SendDeploymentWebhook;
use App\Models\Deployment;
use App\Models\DeploymentWebhookDelivery;
use App\Models\Project;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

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

    /** Completed deliveries retained per project; in-flight rows are never pruned. */
    public const HISTORY_LIMIT = 100;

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

    /**
     * Reserve a delivery row for a finished revision and hand it to the queue.
     *
     * The row is written before the job is dispatched, so a project has a
     * visible record the moment a delivery is due and a worker that never runs
     * leaves a `pending` row rather than silence. One row per (project,
     * revision, event) is the idempotency key: a second dispatch of the same
     * event reuses the existing row instead of creating a duplicate, and a
     * delivery that already succeeded is never sent again.
     *
     * A project with no callback URL gets no row at all. The webhook is opt-in,
     * and filling the history of every project with "not configured" would hide
     * the failures of the projects that did configure one.
     */
    public function dispatch(Deployment $deployment): ?DeploymentWebhookDelivery
    {
        $delivery = $this->reserve($deployment);

        if ($delivery instanceof DeploymentWebhookDelivery && $delivery->isPending()) {
            $this->enqueue($delivery);
        }

        $project = Project::find($delivery?->project_id);
        if ($project instanceof Project) {
            $this->pruneHistory($project);
        }

        return $delivery;
    }

    /**
     * Write the durable outbox row without dispatching a queue job.
     *
     * Callers that are already inside the deployment transaction use this
     * method so a process dying after commit leaves a pending row that the
     * maintenance pass can requeue.
     */
    public function reserve(Deployment $deployment): ?DeploymentWebhookDelivery
    {
        // Read the project fresh rather than through the deployment's cached
        // relation: the callback URL may have been set after that relation was
        // loaded, and a stale empty value would silently skip the delivery.
        $project = Project::find($deployment->project_id);

        if (! $project instanceof Project) {
            return null;
        }

        $url = (string) $project->webhook_url;

        if ($url === '') {
            return null;
        }

        return DeploymentWebhookDelivery::query()->createOrFirst(
            [
                'project_id' => $project->id,
                'deployment_id' => $deployment->id,
                'event' => 'deployment.'.$deployment->status,
            ],
            ['status' => DeploymentWebhookDelivery::STATUS_PENDING],
        );
    }

    /**
     * Recover pending outbox rows after a process died between commit and queue
     * dispatch. Unique jobs make requeueing an already-running delivery safe.
     */
    public function requeuePending(int $minimumAgeSeconds = 60): int
    {
        $cutoff = now()->subSeconds(max(0, $minimumAgeSeconds));
        $deliveries = DeploymentWebhookDelivery::query()
            ->where('status', DeploymentWebhookDelivery::STATUS_PENDING)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('created_at')
            ->limit(500)
            ->get();

        foreach ($deliveries as $delivery) {
            $this->enqueue($delivery);
        }

        return $deliveries->count();
    }

    /**
     * Queue one more attempt at a delivery that has reached a terminal failure.
     *
     * Pending deliveries are still owned by the queue; allowing a manual retry
     * while one is in flight would create two outbound requests for one event.
     */
    public function retry(DeploymentWebhookDelivery $delivery): DeploymentWebhookDelivery
    {
        $project = $delivery->project()->first();
        if (! $project instanceof Project || ! $project->webhook_url || ! $project->webhook_secret) {
            throw ValidationException::withMessages([
                'webhook_url' => 'Atur URL dan secret webhook sebelum mengirim ulang.',
            ]);
        }

        $claimed = $project->webhookDeliveries()
            ->whereKey($delivery->id)
            ->where('status', DeploymentWebhookDelivery::STATUS_FAILED)
            ->update([
                'status' => DeploymentWebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'response_status' => null,
                'last_error' => null,
                'last_attempt_at' => null,
                'delivered_at' => null,
            ]);

        if ($claimed !== 1) {
            throw ValidationException::withMessages([
                'delivery' => 'Hanya pengiriman yang gagal yang dapat dikirim ulang.',
            ]);
        }

        $delivery->refresh();
        $this->enqueue($delivery);

        return $delivery;
    }

    /** A queue or sync-consumer failure must never undo a finished revision. */
    private function enqueue(DeploymentWebhookDelivery $delivery): void
    {
        try {
            SendDeploymentWebhook::dispatch($delivery->id);
        } catch (Throwable) {
            DeploymentWebhookDelivery::query()
                ->whereKey($delivery->id)
                ->where('status', DeploymentWebhookDelivery::STATUS_PENDING)
                ->update([
                    'status' => DeploymentWebhookDelivery::STATUS_FAILED,
                    'last_error' => 'Pengiriman webhook tidak dapat diantrekan atau diselesaikan.',
                ]);

            Log::warning('Deployment webhook dispatch failed', ['delivery' => $delivery->id]);
        }
    }

    /**
     * The deliveries a project can inspect, newest first.
     *
     * @return list<DeploymentWebhookDelivery>
     */
    public function recentFor(Project $project, int $limit = 15): array
    {
        return array_values($project->webhookDeliveries()
            ->with('deployment:id,status,original_name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->all());
    }

    /**
     * Keep the newest completed rows without deleting work still owned by the queue.
     *
     * @return int number of rows removed
     */
    public function pruneHistory(Project $project): int
    {
        $completed = $project->webhookDeliveries()
            ->whereIn('status', [DeploymentWebhookDelivery::STATUS_DELIVERED, DeploymentWebhookDelivery::STATUS_FAILED]);

        $removed = 0;
        while (($expired = (clone $completed)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->skip(self::HISTORY_LIMIT)
            ->take(500)
            ->pluck('id'))->isNotEmpty()) {
            $removed += (clone $completed)->whereKey($expired)->delete();
        }

        return $removed;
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

        if (isset($parts['user'], $parts['pass']) || isset($parts['fragment'])) {
            throw ValidationException::withMessages([
                'webhook_url' => 'URL webhook tidak boleh memuat kredensial atau fragmen URL.',
            ]);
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
     * Pin the request to an address that passed the SSRF check. Without this,
     * DNS can return a public address during validation and a private address
     * when the HTTP client connects a moment later.
     *
     * @return array{curl?: array<int, list<string>>}
     */
    public function httpOptions(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }

        $host = $this->normalizeHost($parts['host']);
        if ($this->literalIpv4($host) !== null || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $addresses = $this->resolve($host);
        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                throw ValidationException::withMessages([
                    'webhook_url' => 'URL webhook tidak boleh mengarah ke alamat internal atau lokal.',
                ]);
            }
        }

        $address = $addresses[0] ?? null;
        if ($address === null) {
            throw ValidationException::withMessages(['webhook_url' => 'Host webhook tidak dapat diresolusi.']);
        }

        $port = (int) ($parts['port'] ?? (strtolower((string) $parts['scheme']) === 'https' ? 443 : 80));
        $resolved = str_contains($address, ':') ? '['.$address.']' : $address;

        return [
            'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$resolved}"]],
        ];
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
