<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Models\DeploymentWebhookDelivery;
use App\Models\Project;
use App\Services\DeploymentWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Delivers a signed deployment event to a project's registered callback URL.
 *
 * Queued so a slow or dead consumer cannot delay the deployment itself. A
 * non-2xx response throws, which lets the queue retry; the deployment's own
 * status is never affected. Every attempt is recorded on the delivery row the
 * service reserved, so a project can see what its consumer answered — including
 * the deliveries that never succeeded.
 */
class SendDeploymentWebhook implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 20;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** Keep duplicate dispatches from creating concurrent outbound requests. */
    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return $this->deliveryId;
    }

    public function __construct(public string $deliveryId) {}

    public function handle(): void
    {
        $delivery = DeploymentWebhookDelivery::find($this->deliveryId);

        if (! $delivery instanceof DeploymentWebhookDelivery || ! $delivery->isPending()) {
            return;
        }

        $deployment = $delivery->deployment;
        $project = $delivery->project;

        if (! $deployment instanceof Deployment || ! $project instanceof Project || $deployment->project_id !== $project->id) {
            $this->recordTerminalFailure($delivery, 'Proyek atau revisi pengiriman tidak tersedia.');

            return;
        }

        $url = (string) $project->webhook_url;

        if ($url === '' || ! $project->webhook_secret) {
            $this->recordTerminalFailure($delivery, 'URL atau secret webhook sudah dihapus dari proyek ini.');

            return;
        }

        // Re-check at send time: DNS can have changed since registration, and
        // "safe when saved" is not the same as "safe now". A blocked target is
        // terminal — retrying would not make it safe — so it is recorded and
        // this returns instead of throwing.
        try {
            app(DeploymentWebhookService::class)->assertDeliverable($url);
        } catch (ValidationException $exception) {
            Log::warning('Deployment webhook blocked by safety check', [
                'project' => $project->id,
                'delivery' => $delivery->id,
            ]);

            $this->recordTerminalFailure(
                $delivery,
                (string) ($exception->validator->errors()->first('webhook_url') ?: 'URL webhook ditolak pemeriksaan keamanan.'),
            );

            return;
        }

        try {
            $httpOptions = app(DeploymentWebhookService::class)->httpOptions($url);
        } catch (ValidationException $exception) {
            $this->recordTerminalFailure(
                $delivery,
                (string) ($exception->validator->errors()->first('webhook_url') ?: 'URL webhook ditolak pemeriksaan keamanan.'),
            );

            return;
        }

        $delivery->forceFill([
            'attempts' => $delivery->attempts + 1,
            'last_attempt_at' => now(),
            'response_status' => null,
            'last_error' => null,
        ])->save();

        $payload = json_encode([
            'event' => $delivery->event,
            'delivery' => [
                'id' => $delivery->id,
                'attempt' => $delivery->attempts,
            ],
            'project' => [
                'id' => $project->id,
                'slug' => $project->slug,
                'name' => $project->name,
            ],
            'deployment' => [
                'id' => $deployment->id,
                'status' => $deployment->status,
                'source' => $deployment->source,
                'file_count' => $deployment->file_count,
                'total_size' => $deployment->total_size,
                'failure_reason' => $deployment->failure_reason,
                'published_at' => $deployment->published_at->toIso8601String(),
            ],
            'occurred_at' => $delivery->created_at->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $signature = hash_hmac('sha256', $payload, (string) $project->webhook_secret);

        try {
            $response = Http::connectTimeout(3)
                ->timeout(10)
                ->withoutRedirecting()
                ->withOptions($httpOptions)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-Luncur-Signature' => 'sha256='.$signature,
                    'X-Luncur-Event' => $delivery->event,
                    'X-Luncur-Delivery' => $delivery->id,
                ])
                ->withBody($payload, 'application/json')
                ->post($url);
        } catch (ConnectionException) {
            $reason = 'Koneksi webhook gagal atau melewati batas waktu.';
            $delivery->forceFill(['last_error' => $reason])->save();

            // Exception messages can contain credentials embedded in the callback URL.
            throw new RuntimeException($reason);
        }

        if ($response->successful()) {
            $delivery->forceFill([
                'status' => DeploymentWebhookDelivery::STATUS_DELIVERED,
                'response_status' => $response->status(),
                'last_error' => null,
                'delivered_at' => now(),
            ])->save();
            $this->pruneHistory($delivery);

            return;
        }

        Log::warning('Deployment webhook rejected', [
            'project' => $project->id,
            'delivery' => $delivery->id,
            'status' => $response->status(),
        ]);

        $reason = "Webhook ditolak dengan status {$response->status()}.";
        $delivery->forceFill([
            'response_status' => $response->status(),
            'last_error' => $reason,
        ])->save();

        throw new RuntimeException($reason);
    }

    /**
     * Queue failure is terminal: Laravel calls this after all configured
     * attempts are exhausted, so the history can safely stop saying pending.
     */
    public function failed(?Throwable $exception): void
    {
        $delivery = DeploymentWebhookDelivery::find($this->deliveryId);

        if (! $delivery instanceof DeploymentWebhookDelivery || ! $delivery->isPending()) {
            return;
        }

        $delivery->forceFill([
            'status' => DeploymentWebhookDelivery::STATUS_FAILED,
            'last_error' => $delivery->last_error ?? 'Pengiriman webhook gagal setelah percobaan antrean berakhir.',
        ])->save();
        $this->pruneHistory($delivery);
    }

    private function recordTerminalFailure(DeploymentWebhookDelivery $delivery, string $reason): void
    {
        $delivery->forceFill([
            'status' => DeploymentWebhookDelivery::STATUS_FAILED,
            'attempts' => $delivery->attempts + 1,
            'response_status' => null,
            'last_error' => Str::limit($reason, 500, ''),
            'last_attempt_at' => now(),
        ])->save();
        $this->pruneHistory($delivery);
    }

    private function pruneHistory(DeploymentWebhookDelivery $delivery): void
    {
        $project = $delivery->project;
        if ($project instanceof Project) {
            app(DeploymentWebhookService::class)->pruneHistory($project);
        }
    }
}
