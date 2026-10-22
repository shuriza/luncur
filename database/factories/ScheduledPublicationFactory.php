<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\ScheduledPublication;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledPublication>
 */
class ScheduledPublicationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'publish_at' => now()->addHour(),
            'status' => ScheduledPublication::STATUS_PENDING,
            'configuration' => ['routing' => 'static', 'not_found' => null, 'redirects' => []],
            'note' => null,
            'published_release_id' => null,
            'last_error' => null,
        ];
    }

    /**
     * Attach real parents, because a schedule without a revision it can publish
     * is not a state the application can ever observe.
     */
    public function forDeployment(Deployment $deployment): static
    {
        return $this->state(fn (): array => [
            'project_id' => $deployment->project_id,
            'deployment_id' => $deployment->id,
            'requested_by' => $deployment->actor_id,
        ]);
    }

    public function requestedBy(User $user): static
    {
        return $this->state(fn (): array => ['requested_by' => $user->id]);
    }

    /** Already in the past, so the runner picks it up on its next pass. */
    public function due(): static
    {
        return $this->state(fn (): array => ['publish_at' => now()->subMinute()]);
    }

    public function withProject(Project $project): static
    {
        return $this->state(fn (): array => ['project_id' => $project->id]);
    }
}
