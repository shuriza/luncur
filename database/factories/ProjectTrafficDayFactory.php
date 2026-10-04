<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectTrafficDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectTrafficDay>
 */
class ProjectTrafficDayFactory extends Factory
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
            'day' => now('UTC')->toDateString(),
            'path' => '/',
            'views' => fake()->numberBetween(1, 50),
        ];
    }

    public function on(string $day): static
    {
        return $this->state(fn (): array => ['day' => $day]);
    }

    public function forPath(string $path): static
    {
        return $this->state(fn (): array => ['path' => $path]);
    }
}
