<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Release>
 */
class ReleaseFactory extends Factory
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
            'deployment_id' => Deployment::factory(),
            'actor_id' => User::factory(),
            'configuration' => ['routing' => 'static', 'not_found' => null],
            'action' => 'publish',
            'note' => null,
        ];
    }

    /**
     * Indicate that the release serves as a single-page application.
     */
    public function spa(?string $notFoundDocument = '404.html'): static
    {
        return $this->state(fn (): array => [
            'configuration' => ['routing' => 'spa', 'not_found' => $notFoundDocument],
        ]);
    }
}
