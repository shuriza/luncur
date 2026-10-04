<?php

namespace Database\Factories;

use App\Models\CustomDomain;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CustomDomain>
 */
class CustomDomainFactory extends Factory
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
            'host' => fake()->unique()->domainName(),
            'verification_token' => Str::random(40),
            'status' => CustomDomain::STATUS_PENDING,
            'verified_at' => null,
        ];
    }

    /**
     * Indicate that ownership has been proven by a TXT record.
     */
    public function verified(): static
    {
        return $this->state(fn (): array => [
            'status' => CustomDomain::STATUS_VERIFIED,
            'verified_at' => now(),
        ]);
    }

    /**
     * Attach the domain to a specific project instead of creating one.
     */
    public function forProject(Project $project): static
    {
        return $this->state(fn (): array => [
            'project_id' => $project->id,
        ]);
    }
}
