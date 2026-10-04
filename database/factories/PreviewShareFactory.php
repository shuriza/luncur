<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\PreviewShare;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PreviewShare>
 */
class PreviewShareFactory extends Factory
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
            'created_by' => User::factory(),
            'token_hash' => hash('sha256', fake()->unique()->uuid()),
            'label' => null,
            'expires_at' => now()->addDay(),
            'revoked_at' => null,
            'access_count' => 0,
            'last_accessed_at' => null,
        ];
    }

    /**
     * Indicate that the share never expires.
     */
    public function withoutExpiry(): static
    {
        return $this->state(fn (): array => [
            'expires_at' => null,
        ]);
    }

    /**
     * Indicate that the share has expired.
     */
    public function expired(): static
    {
        return $this->state(fn (): array => [
            'expires_at' => now()->subMinute(),
        ]);
    }

    /**
     * Indicate that the share was revoked.
     */
    public function revoked(): static
    {
        return $this->state(fn (): array => [
            'revoked_at' => now(),
        ]);
    }
}
