<?php

namespace Tests\Feature;

use App\Jobs\SendDeploymentWebhook;
use App\Models\Deployment;
use App\Models\DeploymentWebhookDelivery;
use App\Models\Project;
use App\Models\User;
use App\Services\DeploymentWebhookService;
use App\Services\ProjectMembershipService;
use App\Services\ProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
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

        config(['inertia.ssr.enabled' => false]);

        Http::preventStrayRequests();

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

    public function test_a_stale_retry_claim_does_not_enqueue_a_second_job(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $service = app(DeploymentWebhookService::class);
        $service->register($project, 'https://ci.example.test/hooks');
        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $failed = DeploymentWebhookDelivery::factory()->for($project)->for($deployment)->failed()->create();
        $stale = $failed->fresh();

        $service->retry($failed);
        try {
            $service->retry($stale);
            $this->fail('A second retry must not claim an already pending delivery.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('delivery', $exception->errors());
        }

        $this->assertTrue($failed->fresh()->isPending());
        Queue::assertPushed(SendDeploymentWebhook::class, 1);
    }

    public function test_pending_outbox_deliveries_can_be_requeued_after_a_dispatch_gap(): void
    {
        Queue::fake();
        $this->freezeTime();
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $service = app(DeploymentWebhookService::class);
        $service->register($project, 'https://ci.example.test/hooks');
        $deployment = Deployment::factory()->for($project)->create([
            'actor_id' => $owner->id,
            'status' => Deployment::STATUS_READY,
        ]);
        $delivery = $service->reserve($deployment);

        $this->travel(2)->minutes();
        $this->assertSame(1, $service->requeuePending());
        Queue::assertPushed(SendDeploymentWebhook::class, fn (SendDeploymentWebhook $job): bool => $job->deliveryId === $delivery->id);
    }

    public function test_disabled_webhook_before_handle_is_recorded_without_an_http_request(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $service = app(DeploymentWebhookService::class);
        $service->register($project, 'https://ci.example.test/hooks');
        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = $service->dispatch($deployment);
        $service->register($project->fresh(), null);

        (new SendDeploymentWebhook($delivery->id))->handle();

        Http::assertNothingSent();
        $this->assertTrue($delivery->fresh()->isFailed());
    }

    public function test_url_is_revalidated_at_send_time_and_internal_target_is_never_contacted(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $service = app(DeploymentWebhookService::class);
        $service->register($project, 'https://ci.example.test/hooks');
        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = $service->dispatch($deployment);
        $this->app->instance(DeploymentWebhookService::class, new DeploymentWebhookService(
            fn (string $host): array => ['127.0.0.1'],
        ));

        (new SendDeploymentWebhook($delivery->id))->handle();

        Http::assertNothingSent();
        $this->assertTrue($delivery->fresh()->isFailed());
    }

    public function test_webhook_urls_cannot_embed_credentials_or_fragments(): void
    {
        $service = app(DeploymentWebhookService::class);

        foreach (['https://user:pass@ci.example.test/hooks', 'https://ci.example.test/hooks#secret'] as $url) {
            try {
                $service->assertDeliverable($url);
                $this->fail('Unsafe webhook URL should be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('webhook_url', $exception->errors());
            }
        }
    }

    public function test_retry_preserves_the_signed_delivery_identity_and_deployment_status(): void
    {
        $this->freezeTime();
        Queue::fake();
        Http::fake(['https://ci.example.test/hooks' => Http::sequence()->pushStatus(503)->pushStatus(200)]);
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');
        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $job = new SendDeploymentWebhook($delivery->id);

        try {
            $job->handle();
            $this->fail('A failed consumer response must enter the queue retry path.');
        } catch (\RuntimeException) {
            $this->assertSame(503, $delivery->fresh()->response_status);
        }
        $this->travel(1)->minute();
        $job->handle();

        $requests = Http::recorded();
        $this->assertCount(2, $requests);
        foreach ($requests as [$request]) {
            $this->assertTrue($request->hasHeader('X-Luncur-Delivery', $delivery->id));
            $this->assertTrue($request->hasHeader('X-Luncur-Signature', 'sha256='.hash_hmac('sha256', $request->body(), $project->webhook_secret)));
            $this->assertSame($delivery->id, $request['delivery']['id']);
            $this->assertSame($delivery->created_at->toIso8601String(), $request['occurred_at']);
        }
        $this->assertSame(Deployment::STATUS_READY, $deployment->fresh()->status);
        $this->assertTrue($delivery->fresh()->isDelivered());
        $this->assertSame(2, $delivery->fresh()->attempts);
    }

    public function test_sync_dispatch_http_failure_does_not_propagate_or_change_deployment(): void
    {
        Http::fake(['https://ci.example.test/*' => Http::response('busy', 503)]);
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');
        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id, 'status' => 'ready']);

        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);

        $this->assertNotNull($delivery);
        $this->assertSame('ready', $deployment->fresh()->status);
        $this->assertTrue($delivery->fresh()->isFailed());
        $this->assertSame(503, $delivery->fresh()->response_status);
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

        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $this->assertNotNull($delivery);

        (new SendDeploymentWebhook($delivery->id))->handle();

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
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);

        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $this->assertNotNull($delivery);

        try {
            (new SendDeploymentWebhook($delivery->id))->handle();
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
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);

        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $this->assertNotNull($delivery);

        $this->expectException(\RuntimeException::class);

        (new SendDeploymentWebhook($delivery->id))->handle();
    }

    public function test_dispatch_is_queued_and_skipped_when_no_url_is_set(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $this->assertNull(app(DeploymentWebhookService::class)->dispatch($deployment));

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

    /**
     * A delivery is recorded when a revision reaches its final state, and it
     * carries the status the consumer answered.
     */
    public function test_a_delivery_is_recorded_and_marked_delivered(): void
    {
        Http::fake(['https://ci.example.test/*' => Http::response('', 200)]);
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);

        $this->assertNotNull($delivery);
        $this->assertTrue($delivery->isPending());

        (new SendDeploymentWebhook($delivery->id))->handle();

        $this->assertTrue($delivery->fresh()->isDelivered());
        $this->assertSame(1, $delivery->fresh()->attempts);
        $this->assertSame(200, $delivery->fresh()->response_status);
        $this->assertNotNull($delivery->fresh()->delivered_at);
    }

    /**
     * A rejected delivery keeps the status the consumer answered, so the
     * history can distinguish a 404 endpoint from a timeout.
     */
    public function test_a_rejected_delivery_records_the_response_status_and_stays_pending(): void
    {
        Http::fake(['https://ci.example.test/*' => Http::response('missing', 404)]);
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $this->assertNotNull($delivery);

        try {
            (new SendDeploymentWebhook($delivery->id))->handle();
            $this->fail('A 404 should be treated as a failed delivery.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertTrue($delivery->fresh()->isPending());
        $this->assertSame(404, $delivery->fresh()->response_status);
    }

    /**
     * Only once every attempt is spent does a delivery stop being retried.
     */
    public function test_a_delivery_becomes_failed_once_the_attempts_are_spent(): void
    {
        Http::fake(['https://ci.example.test/*' => Http::response('busy', 503)]);
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $this->assertNotNull($delivery);

        $job = new SendDeploymentWebhook($delivery->id);

        try {
            $job->handle();
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertTrue($delivery->fresh()->isPending());

        $job->failed(new \RuntimeException('Webhook ditolak dengan status 503.'));

        $this->assertTrue($delivery->fresh()->isFailed());
        $this->assertNotNull($delivery->fresh()->last_error);
    }

    /**
     * A dispatch repeated for the same revision and event must not queue a
     * second delivery: the consumer would otherwise receive the same event
     * twice under two different delivery ids.
     */
    public function test_dispatching_the_same_event_twice_reuses_one_delivery(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);

        $first = app(DeploymentWebhookService::class)->dispatch($deployment);
        $second = app(DeploymentWebhookService::class)->dispatch($deployment);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, DeploymentWebhookDelivery::query()->count());
        Queue::assertPushed(SendDeploymentWebhook::class, 1);
    }

    /**
     * A delivery that already succeeded is never sent again, even if the
     * revision is dispatched a second time.
     */
    public function test_a_delivered_webhook_is_not_sent_again(): void
    {
        Http::fake(['https://ci.example.test/*' => Http::response('', 200)]);

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $this->assertNotNull($delivery);

        (new SendDeploymentWebhook($delivery->id))->handle();
        $this->assertTrue($delivery->fresh()->isDelivered());

        Queue::fake();
        app(DeploymentWebhookService::class)->dispatch($deployment);

        Queue::assertNotPushed(SendDeploymentWebhook::class);
    }

    /**
     * The history is bounded: a project that publishes every minute must not
     * keep one row per revision forever.
     */
    public function test_the_delivery_history_stays_bounded(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $otherProject = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $limit = DeploymentWebhookService::HISTORY_LIMIT;
        $pendingDeployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $oldPending = DeploymentWebhookDelivery::factory()->for($project)->for($pendingDeployment)->create();
        $otherDeployment = Deployment::factory()->for($otherProject)->create(['actor_id' => $owner->id]);
        $otherDelivery = DeploymentWebhookDelivery::factory()->for($otherProject)->for($otherDeployment)->failed()->create();

        for ($index = 0; $index < $limit + 10; $index++) {
            $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
            DeploymentWebhookDelivery::factory()->for($project)->for($deployment)->failed()->create();
        }

        $oldestTerminal = $project->webhookDeliveries()->where('status', 'failed')->oldest('id')->firstOrFail();
        $removed = app(DeploymentWebhookService::class)->pruneHistory($project);

        $this->assertSame(10, $removed);
        $this->assertModelMissing($oldestTerminal);

        $this->assertTrue($oldPending->fresh()->isPending());
        $this->assertDatabaseHas('deployment_webhook_deliveries', ['id' => $oldPending->id]);
        $this->assertSame($limit, DeploymentWebhookDelivery::query()->where('project_id', $project->id)->whereIn('status', ['delivered', 'failed'])->count());
        $this->assertDatabaseHas('deployment_webhook_deliveries', ['id' => $otherDelivery->id]);
    }

    /**
     * A retry re-queues the delivery and clears the previous failure, so the
     * history shows what the latest attempt did.
     */
    public function test_a_failed_delivery_can_be_retried(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = DeploymentWebhookDelivery::factory()
            ->for($project)
            ->for($deployment)
            ->failed('Webhook ditolak dengan status 503.')
            ->create();

        $this->actingAs($owner)
            ->post(route('projects.webhook.deliveries.retry', [$project, $delivery]))
            ->assertRedirect();

        $delivery->refresh();
        $this->assertTrue($delivery->isPending());
        $this->assertSame(0, $delivery->attempts);
        $this->assertNull($delivery->last_error);

        Queue::assertPushed(SendDeploymentWebhook::class, 1);
    }

    /**
     * A member who cannot manage settings must not be able to trigger a
     * delivery to an endpoint they are not allowed to see.
     */
    public function test_a_viewer_cannot_retry_a_delivery(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'studio']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = DeploymentWebhookDelivery::factory()
            ->for($project)
            ->for($deployment)
            ->failed()
            ->create();

        $email = 'viewer@example.test';
        $invitation = app(ProjectMembershipService::class)->invite($project, $owner, $email, 'viewer');
        $viewer = User::factory()->create(['email' => $email]);
        app(ProjectMembershipService::class)->accept($viewer, $invitation['token']);

        $this->actingAs($viewer)
            ->post(route('projects.webhook.deliveries.retry', [$project, $delivery]))
            ->assertForbidden();

        $this->assertTrue($delivery->fresh()->isFailed());
        Queue::assertNotPushed(SendDeploymentWebhook::class);
    }

    /**
     * A delivery belonging to another project must not be reachable by id:
     * the scoped binding refuses to resolve it rather than authorizing it.
     */
    public function test_a_delivery_cannot_be_retried_from_another_project(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['plan' => 'studio']);
        $project = Project::factory()->for($owner)->create();
        $other = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = DeploymentWebhookDelivery::factory()
            ->for($project)
            ->for($deployment)
            ->failed()
            ->create();

        $this->actingAs($owner)
            ->post(route('projects.webhook.deliveries.retry', [$other, $delivery]))
            ->assertNotFound();

        $this->assertTrue($delivery->fresh()->isFailed());
        Queue::assertNotPushed(SendDeploymentWebhook::class);
    }

    /**
     * The history is part of the same integration as the callback URL, so a
     * viewer gets an empty list rather than the endpoint and its statuses.
     */
    public function test_the_delivery_history_is_only_exposed_to_a_manager(): void
    {
        $owner = User::factory()->create(['plan' => 'studio']);
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        DeploymentWebhookDelivery::factory()->for($project)->for($deployment)->failed()->create();

        $this->actingAs($owner)
            ->get(route('projects.show', $project))
            ->assertInertia(fn ($page) => $page
                ->component('projects/show')
                ->has('project.webhookDeliveries', 1));

        $email = 'viewer@example.test';
        $invitation = app(ProjectMembershipService::class)->invite($project, $owner, $email, 'viewer');
        $viewer = User::factory()->create(['email' => $email]);
        app(ProjectMembershipService::class)->accept($viewer, $invitation['token']);

        $this->actingAs($viewer)
            ->get(route('projects.show', $project))
            ->assertInertia(fn ($page) => $page
                ->component('projects/show')
                ->where('project.webhookDeliveries', []));
    }

    /**
     * Deleting a project removes its delivery history with it, so the rows
     * cannot outlive the tenant they describe.
     */
    public function test_delivery_history_is_removed_with_the_project(): void
    {
        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();

        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = DeploymentWebhookDelivery::factory()->for($project)->for($deployment)->create();

        $this->assertModelExists($delivery);

        app(ProjectService::class)->purge($project);

        $this->assertModelMissing($delivery);
    }

    public function test_connection_failures_clear_old_http_status_without_leaking_callback_credentials(): void
    {
        Queue::fake();
        $url = 'https://ci.example.test/hooks/private-token';
        Http::fake([$url => fn () => throw new ConnectionException('Timeout connecting to '.$url)]);
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, $url);
        $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
        $delivery = app(DeploymentWebhookService::class)->dispatch($deployment);
        $delivery->forceFill(['response_status' => 503])->save();
        $job = new SendDeploymentWebhook($delivery->id);

        try {
            $job->handle();
            $this->fail('A connection failure must be retried.');
        } catch (\RuntimeException $exception) {
            $this->assertStringNotContainsString('private-token', $exception->getMessage());
        }
        $job->failed(new \RuntimeException('Raw failure '.$url));

        $delivery->refresh();
        $this->assertTrue($delivery->isFailed());
        $this->assertNull($delivery->response_status);
        $this->assertStringNotContainsString('private-token', $delivery->last_error);
        $this->assertSame(Deployment::STATUS_READY, $deployment->fresh()->status);
    }

    public function test_pending_and_delivered_rows_cannot_be_manually_retried(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        app(DeploymentWebhookService::class)->register($project, 'https://ci.example.test/hooks');

        foreach (['pending', 'delivered'] as $status) {
            $deployment = Deployment::factory()->for($project)->create(['actor_id' => $owner->id]);
            $delivery = DeploymentWebhookDelivery::factory()->for($project)->for($deployment)->create(['status' => $status]);

            $this->actingAs($owner)
                ->post(route('projects.webhook.deliveries.retry', [$project, $delivery]))
                ->assertSessionHasErrors('delivery');

            $this->assertSame($status, $delivery->fresh()->status);
        }

        Queue::assertNotPushed(SendDeploymentWebhook::class);
    }

    public function test_guests_and_other_tenants_cannot_retry_a_delivery(): void
    {
        Queue::fake();
        $delivery = DeploymentWebhookDelivery::factory()->failed()->create();
        $project = $delivery->project;

        $this->post(route('projects.webhook.deliveries.retry', [$project, $delivery]))
            ->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())
            ->post(route('projects.webhook.deliveries.retry', [$project, $delivery]))
            ->assertForbidden();

        $this->assertTrue($delivery->fresh()->isFailed());
        Queue::assertNotPushed(SendDeploymentWebhook::class);
    }
}
