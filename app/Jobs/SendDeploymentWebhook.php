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
use RuntimeException;

/**
 * Delivers a signed deployment event to a project's registered callback URL.
 *
 * Queued so a slow or dead consumer cannot delay the deployment itself. A
 * non-2xx response throws, which lets the queue retry; the deployment's own
 * status is never affected.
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
        // "safe when saved" is not the same as "safe now". A blocked target is
        // terminal — retrying would not make it safe — so this returns instead
        // of throwing.
        try {
            app(DeploymentWebhookService::class)->assertDeliverable($url);
        } catch (ValidationException $exception) {
            Log::warning('Deployment webhook blocked by safety check', [
                'project' => $project->id,
                'deployment' => $deployment->id,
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

        /*
         * Redirects are not followed. The guard above only proves the *initial*
         * URL is safe; a consumer that answers `302 Location: http://169.254.169.254/`
         * would otherwise redirect this request into the internal network, and
         * Guzzle follows redirects by default. A 3xx is therefore a failed
         * delivery, not something to chase.
         */
        $response = Http::timeout(10)
            ->withoutRedirecting()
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

            // Throwing is what makes the queue honour `$tries`. `$this->fail()`
            // would mark the job failed permanently on the first bad response.
            throw new RuntimeException("Webhook ditolak dengan status {$response->status()}.");
        }
    }
}
