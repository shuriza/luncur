<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Deployment>
 */
class DeploymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'actor_id' => User::factory(),
            'source' => 'upload',
            'original_name' => fake()->slug().'.zip',
            'file_count' => 1,
            'total_size' => 1024,
            'reserved_size' => 0,
            'status' => Deployment::STATUS_READY,
            'failure_reason' => null,
            'heartbeat_at' => now(),
            'note' => null,
            'published_at' => now(),
        ];
    }

    /**
     * Indicate that the revision is still being prepared by a job.
     */
    public function processing(): static
    {
        return $this->state(fn (): array => [
            'status' => Deployment::STATUS_PROCESSING,
            'file_count' => 0,
            'total_size' => 0,
            'reserved_size' => 1024,
            'heartbeat_at' => now(),
        ]);
    }

    /**
     * Indicate that the revision failed to prepare.
     */
    public function failed(string $reason = 'Unggahan tidak dapat diekstrak.'): static
    {
        return $this->state(fn (): array => [
            'status' => Deployment::STATUS_FAILED,
            'failure_reason' => $reason,
        ]);
    }

    /**
     * Attach the revision to a specific project instead of creating one.
     */
    public function forProject(Project $project): static
    {
        return $this->state(fn (): array => [
            'project_id' => $project->id,
        ]);
    }
}
