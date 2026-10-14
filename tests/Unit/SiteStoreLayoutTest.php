<?php

namespace Tests\Unit;

use App\Models\Deployment;
use App\Models\Project;
use App\Services\DeploymentCommitter;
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
}
