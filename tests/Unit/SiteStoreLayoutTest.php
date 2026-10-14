<?php

namespace Tests\Unit;

use App\Models\Deployment;
use App\Models\Project;
use App\Services\DeploymentCommitter;
use App\Services\StorageAreas;
use App\Services\StorageMaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The layout of the private site store.
 *
 * `sites/{projectId}/{deploymentId}` is how maintenance attributes a directory
 * to an owner, and it is also how the writer names the directory it creates. If
 * the two ever disagree, maintenance would sweep a directory it believes is
 * orphaned while the writer still serves from it — so both forms resolve through
 * one helper, and this test fails the moment they drift apart.
 */
class SiteStoreLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_model_and_identifier_forms_agree(): void
    {
        $project = Project::factory()->create();
        $deployment = Deployment::factory()->for($project)->create();

        $committer = app(DeploymentCommitter::class);

        $this->assertSame(
            $committer->directoryFor($project->id, $deployment->id),
            $committer->directory($project, $deployment),
        );
    }

    public function test_the_layout_is_sites_project_deployment(): void
    {
        $committer = app(DeploymentCommitter::class);

        $this->assertSame(
            storage_path('app/private/sites/proyek-1/revisi-2'),
            $committer->directoryFor('proyek-1', 'revisi-2'),
        );
    }

    /**
     * The areas are named in one place because the sweeper, the writer, and the
     * quota report all look them up by name. Renaming one in isolation would
     * leave content in a directory nobody sweeps.
     */
    public function test_the_named_areas_resolve_under_the_private_store(): void
    {
        $this->assertSame(
            storage_path('app/private/sites'),
            StorageAreas::path(StorageAreas::SITES),
        );
        $this->assertSame(
            storage_path('app/private/staging'),
            StorageAreas::path(StorageAreas::STAGING),
        );
        $this->assertSame(
            storage_path('app/private/exports'),
            StorageAreas::path(StorageAreas::EXPORTS),
        );
        $this->assertSame(
            storage_path('app/private/backups'),
            StorageAreas::path(StorageAreas::BACKUPS),
        );
    }

    public function test_maintenance_and_the_writer_agree_on_the_sites_root(): void
    {
        $committer = app(DeploymentCommitter::class);
        $maintenance = app(StorageMaintenanceService::class);

        // The writer nests two levels below the root the sweeper scans, so the
        // sweeper can only attribute a directory it spells the same way.
        $this->assertSame(
            $maintenance->sitesRoot().'/proyek-1/revisi-2',
            $committer->directoryFor('proyek-1', 'revisi-2'),
        );
    }
}
