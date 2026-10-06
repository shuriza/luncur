<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Models\Project;
use App\Services\DeploymentWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Delivers a signed deployment event to a project's registered callback URL.
 *
 * Queued so a slow or dead consumer cannot delay the deployment itself. A
 * non-2xx response is treated as a delivery failure and retried by the queue;
 * the deployment's own status is never affected.
 */
class SendDeploymentWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public string $deploymentId) {}

    public function handle(): void
    {
        $deployment = Deployment::find($this->deploymentId);
        if (! $deployment instanceof Deployment) {
            return;
        }

        $project = $deployment->project;
        if (! $project instanceof Project) {
            return;
        }

        $url = (string) $project->webhook_url;
        if ($url === '') {
            return;
        }

        // Re-check at send time: DNS can have changed since registration, and
        // "safe when saved" is not the same as "safe now".
        try {
            app(DeploymentWebhookService::class)->assertDeliverable($url);
        } catch (ValidationException $exception) {
            Log::warning('Deployment webhook blocked by safety check', [
                'project' => $project->id,
                'deployment' => $deployment->id,
                'url' => $url,
            ]);

            return;
        }

        $payload = json_encode([
            'event' => 'deployment.'.$deployment->status,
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
            'occurred_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $signature = hash_hmac('sha256', $payload, (string) $project->webhook_secret);

        $response = Http::timeout(10)
            ->withHeaders([
                'Content-Type' => 'application/json',
                'X-Luncur-Signature' => 'sha256='.$signature,
                'X-Luncur-Event' => 'deployment.'.$deployment->status,
            ])
            ->withBody($payload, 'application/json')
            ->post($url);

        if (! $response->successful()) {
            Log::warning('Deployment webhook rejected', [
                'project' => $project->id,
                'deployment' => $deployment->id,
                'status' => $response->status(),
            ]);

            // Fail the job so the queue retries it; a persistent failure is
            // recorded on the operation rather than silently dropped.
            $this->fail("Webhook ditolak dengan status {$response->status()}.");
        }
    }
}
