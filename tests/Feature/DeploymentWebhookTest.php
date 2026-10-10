<?php

namespace Tests\Feature;

use App\Jobs\SendDeploymentWebhook;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\DeploymentWebhookService;
use App\Services\ProjectMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Outbound deployment webhooks: the SSRF guard that refuses internal targets,
 * and the signed delivery that tells a pipeline a revision is done.
 */
class DeploymentWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // DNS is unavailable in the test environment, so resolution is stubbed:
        // a public host resolves to a public address, and localhost to loopback.
        $this->app->bind(DeploymentWebhookService::class, fn (): DeploymentWebhookService => new DeploymentWebhookService(
            fn (string $host): array => match ($host) {
                'ci.example.test' => ['93.184.216.34'],
                'localhost' => ['127.0.0.1'],
                default => [],
            },
        ));
    }

    public function test_a_public_url_can_be_registered_and_mints_a_secret(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();

        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $project->refresh();
        $this->assertSame('https://ci.example.test/hooks', $project->webhook_url);
        $this->assertNotNull($project->webhook_secret);
        $this->assertSame(64, strlen($project->webhook_secret));
    }

    public function test_internal_and_local_targets_are_refused(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $service = app(DeploymentWebhookService::class);

        foreach ([
            'http://127.0.0.1/hooks',
            'http://localhost/hooks',
            'http://10.0.0.5/hooks',
            'http://192.168.1.1/hooks',
            'http://169.254.169.254/latest/meta-data',
            'http://[::1]/hooks',
            // IPv4-mapped IPv6: `filter_var` reports this as public, so it is
            // unwrapped and judged as the 127.0.0.1 it embeds.
            'http://[::ffff:127.0.0.1]/hooks',
            // Alternative IPv4 encodings: an HTTP client reads all of these as
            // 127.0.0.1, so they must be resolved as addresses, not hostnames.
            'http://2130706433/hooks',
            'http://0x7f000001/hooks',
            'http://0177.0.0.1/hooks',
            'ftp://example.test/hooks',
            'file:///etc/passwd',
        ] as $url) {
            try {
                $service->register($project, $url);
                $this->fail("Expected {$url} to be refused.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('webhook_url', $exception->errors());
            }
        }

        $this->assertNull($project->fresh()->webhook_url);
    }

    public function test_clearing_the_url_removes_the_webhook(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $service = app(DeploymentWebhookService::class);

        $service->register($project, 'https://ci.example.test/hooks');
        $service->register($project, null);

        $project->refresh();
        $this->assertNull($project->webhook_url);
        $this->assertNull($project->webhook_secret);
    }

    public function test_a_completed_revision_dispatches_a_signed_webhook(): void
    {
        Http::fake(['https://ci.example.test/*' => Http::response('', 200)]);
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);

        (new SendDeploymentWebhook($deployment->id))->handle();

        Http::assertSent(function ($request) use ($project, $deployment): bool {
            $expected = hash_hmac('sha256', $request->body(), (string) $project->webhook_secret);

            return $request->url() === 'https://ci.example.test/hooks'
                && $request->hasHeader('X-Luncur-Signature', 'sha256='.$expected)
                && $request->hasHeader('X-Luncur-Event', 'deployment.'.$deployment->status)
                && str_contains($request->body(), $deployment->id);
        });
    }

    /**
     * A consumer that answers with a redirect must not be able to steer the
     * request into the internal network — the SSRF guard only proves the first
     * URL is safe, and Guzzle follows redirects by default.
     */
    public function test_a_redirecting_consumer_is_not_followed(): void
    {
        Http::fake([
            'https://ci.example.test/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
            'http://169.254.169.254/*' => Http::response('should never be reached', 200),
        ]);

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);

        try {
            (new SendDeploymentWebhook($deployment->id))->handle();
            $this->fail('A 302 should be treated as a failed delivery.');
        } catch (\RuntimeException) {
            // expected
        }

        // The internal address is never contacted.
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '169.254.169.254'));
    }

    /**
     * A transient failure must throw so the queue retries it. `$this->fail()`
     * would mark the job permanently failed on the first bad response.
     */
    public function test_a_rejected_delivery_throws_so_the_queue_can_retry(): void
    {
        Http::fake(['https://ci.example.test/*' => Http::response('busy', 503)]);

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);

        $this->expectException(\RuntimeException::class);

        (new SendDeploymentWebhook($deployment->id))->handle();
    }

    public function test_dispatch_is_queued_and_skipped_when_no_url_is_set(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        app(DeploymentWebhookService::class)->dispatch($deployment);

        Queue::assertNotPushed(SendDeploymentWebhook::class);

        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');
        app(DeploymentWebhookService::class)->dispatch($deployment);

        Queue::assertPushed(SendDeploymentWebhook::class, 1);
    }

    /**
     * The callback URL can embed a provider secret, and a viewer can read the
     * project page, so it must not reach a member who cannot manage settings.
     */
    public function test_the_callback_url_is_only_exposed_to_a_manager(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $this->actingAs($owner)
            ->get(route('projects.show', $project))
            ->assertInertia(fn ($page) => $page
                ->component('projects/show')
                ->where('project.webhookUrl', 'https://ci.example.test/hooks')
                ->where('project.hasWebhookSecret', true));

        $email = 'viewer@example.test';
        $invitation = app(ProjectMembershipService::class)->invite($project, $owner, $email, 'viewer');
        $viewer = User::factory()->create(['email' => $email]);
        app(ProjectMembershipService::class)->accept($viewer, $invitation['token']);

        $this->actingAs($viewer)
            ->get(route('projects.show', $project))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('projects/show')
                ->where('project.webhookUrl', null)
                ->where('project.hasWebhookSecret', false));
    }

    public function test_the_secret_can_be_rotated(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $service = app(DeploymentWebhookService::class);

        $service->register($project, 'https://ci.example.test/hooks');
        $first = $project->fresh()->webhook_secret;

        $second = $service->rotateSecret($project->fresh());

        $this->assertNotSame($first, $second);
        $this->assertSame($second, $project->fresh()->webhook_secret);
    }
}
