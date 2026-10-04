<?php

namespace Tests\Unit\Models;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A project's public state is decided from two columns and one relation, and
 * the served configuration comes from the live release once one exists. Both
 * are easy to get subtly wrong in a way that shows a settings form a
 * configuration nothing is actually serving.
 */
class ProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_project_is_published_only_when_it_has_a_release_and_is_not_suspended(): void
    {
        $this->assertFalse(Project::factory()->make(['published_release_id' => null])->isPublished());
        $this->assertTrue(Project::factory()->make(['published_release_id' => 'release-1'])->isPublished());
        $this->assertFalse(Project::factory()->suspended()->make(['published_release_id' => 'release-1'])->isPublished());
    }

    public function test_a_trashed_project_never_serves_even_when_published(): void
    {
        $servable = Project::factory()->make(['published_release_id' => 'release-1']);
        $trashed = Project::factory()->make(['published_release_id' => 'release-1']);
        $trashed->deleted_at = now();

        $this->assertTrue($servable->isPubliclyServable());
        $this->assertFalse($trashed->isPubliclyServable());
    }

    public function test_ownership_is_by_account_not_by_membership(): void
    {
        $owner = User::factory()->make(['id' => 1]);
        $project = Project::factory()->make(['user_id' => $owner->id]);

        $this->assertTrue($project->isOwnedBy($owner));
        $this->assertFalse($project->isOwnedBy(User::factory()->make(['id' => 2])));
    }

    public function test_the_served_configuration_comes_from_the_live_release(): void
    {
        $project = Project::factory()->make([
            'published_release_id' => 'release-1',
            'configuration' => ['routing' => 'static', 'not_found' => null],
        ]);
        $project->setRelation('publishedRelease', Release::factory()->make([
            'configuration' => [
                'routing' => 'spa',
                'not_found' => '404.html',
                'redirects' => [['from' => '/old', 'to' => '/new', 'status' => 301]],
            ],
        ]));

        $serving = $project->servingConfiguration();

        $this->assertSame('spa', $serving['routing']);
        $this->assertSame('404.html', $serving['not_found']);
        $this->assertSame([['from' => '/old', 'to' => '/new', 'status' => 301]], $serving['redirects']);
    }

    public function test_before_a_release_the_column_is_the_default_and_unknown_routing_falls_back_to_static(): void
    {
        $project = Project::factory()->make([
            'published_release_id' => null,
            'configuration' => ['routing' => 'nonsense', 'not_found' => ''],
        ]);
        $project->setRelation('publishedRelease', null);

        $serving = $project->servingConfiguration();

        $this->assertSame('static', $serving['routing']);
        $this->assertNull($serving['not_found']);
        $this->assertSame([], $serving['redirects']);
    }

    public function test_the_working_deployment_relation_is_resolved_by_column(): void
    {
        $deployment = Deployment::factory()->make();
        $project = Project::factory()->make(['working_deployment_id' => $deployment->id]);

        $this->assertSame($deployment->id, $project->working_deployment_id);
    }
}
