<?php

namespace Database\Factories;

use App\Models\ActivityEvent;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityEvent>
 */
class ActivityEventFactory extends Factory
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
            'action' => 'deployment.published',
            'details' => [],
        ];
    }

    /**
     * Indicate that the event is a platform-level record with no project.
     */
    public function platform(): static
    {
        return $this->state(fn (): array => [
            'project_id' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function withDetails(array $details): static
    {
        return $this->state(fn (): array => [
            'details' => $details,
        ]);
    }
}
