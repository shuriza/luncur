<?php

namespace Tests\Feature;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Notifications\AccountNotifier;
use App\Notifications\DeploymentFailedNotification;
use App\Notifications\DomainVerifiedNotification;
use App\Notifications\StorageNearlyFullNotification;
use App\Services\ProjectAccessService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The owner-facing notices. Each fires once for the event that caused it and
 * carries no secret — a failed revision, a verified host, a nearly-full account.
 */
class OwnerNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_revision_notifies_the_owner_once(): void
    {
        Notification::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $deployment = Deployment::factory()->processing()->for($project)->create([
            'actor_id' => $owner->id,
        ]);

        app(SiteDeploymentService::class)->failDeployment($deployment, 'Arsip tidak dapat dibuka.');
        app(SiteDeploymentService::class)->failDeployment($deployment->fresh(), 'Arsip tidak dapat dibuka lagi.');

        Notification::assertSentToTimes($owner, DeploymentFailedNotification::class, 1);

        // The mail carries the reason and a link, never a token or secret.
        Notification::assertSentTo($owner, DeploymentFailedNotification::class, function (DeploymentFailedNotification $notification) use ($owner, $project): bool {
            $mail = $notification->toMail($owner);

            return str_contains($mail->introLines[0], $project->name)
                && in_array('Alasan: Arsip tidak dapat dibuka.', $mail->introLines, true);
        });
    }

    public function test_verifying_a_domain_notifies_the_owner(): void
    {
        Notification::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $access = app(ProjectAccessService::class);

        $domain = $access->addDomain($project, $owner, 'www.example.test');
        $access->verifyDomain($project, $owner, $domain->id, [$domain->verificationRecord()['value']]);

        Notification::assertSentToTimes($owner, DomainVerifiedNotification::class, 1);
    }

    public function test_a_failed_verification_does_not_notify(): void
    {
        Notification::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        $access = app(ProjectAccessService::class);

        $domain = $access->addDomain($project, $owner, 'www.example.test');

        try {
            $access->verifyDomain($project, $owner, $domain->id, ['luncur-verify=salah']);
        } catch (ValidationException) {
            // expected
        }

        Notification::assertNothingSent();
    }

    public function test_the_storage_warning_fires_once_per_crossing(): void
    {
        Notification::fake();

        $user = User::factory()->create(['plan' => 'legacy']);
        $notifier = app(AccountNotifier::class);

        // Cross the threshold: one notice.
        $notifier->storageNearlyFull($user, 85.0);
        Notification::assertSentToTimes($user, StorageNearlyFullNotification::class, 1);

        // Still above it: the marker keeps it from repeating.
        $notifier->storageNearlyFull($user->fresh(), 90.0);
        Notification::assertSentToTimes($user, StorageNearlyFullNotification::class, 1);

        // Drop below, which clears the marker...
        $notifier->storageNearlyFull($user->fresh(), 10.0);
        $this->assertNull($user->fresh()->storage_warned_at);

        // ...so a later crossing warns again.
        $notifier->storageNearlyFull($user->fresh(), 85.0);
        Notification::assertSentToTimes($user, StorageNearlyFullNotification::class, 2);
    }

    public function test_a_revision_that_pushes_usage_over_the_threshold_warns_the_owner(): void
    {
        Notification::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();

        // The legacy plan allows 10 GB, so 9 GB of recorded revisions is 90%.
        Deployment::factory()->for($project)->create([
            'actor_id' => $owner->id,
            'total_size' => 9 * 1024 * 1024 * 1024,
        ]);

        app(AccountNotifier::class)->storageNearlyFullFor($owner->fresh());

        Notification::assertSentToTimes($owner, StorageNearlyFullNotification::class, 1);
        $this->assertNotNull($owner->fresh()->storage_warned_at);
    }

    /**
     * Freeing space by purging a project must clear the marker, or the warning
     * at the *next* crossing would be suppressed by a marker set at the last.
     */
    public function test_purging_a_project_clears_the_storage_warning_marker(): void
    {
        Notification::fake();

        $owner = User::factory()->create(['plan' => 'legacy']);
        $project = Project::factory()->for($owner)->create();
        Deployment::factory()->for($project)->create([
            'actor_id' => $owner->id,
            'total_size' => 9 * 1024 * 1024 * 1024,
        ]);

        app(AccountNotifier::class)->storageNearlyFullFor($owner->fresh());
        $this->assertNotNull($owner->fresh()->storage_warned_at);

        app(ProjectService::class)->purge($project->fresh());

        $this->assertNull($owner->fresh()->storage_warned_at);
    }
}
