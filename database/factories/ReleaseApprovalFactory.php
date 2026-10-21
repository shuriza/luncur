<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\ReleaseApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReleaseApproval>
 */
class ReleaseApprovalFactory extends Factory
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
            'requested_by' => User::factory(),
            'status' => ReleaseApproval::STATUS_PENDING,
            // Matches an empty normalized configuration; callers that care
            // about a specific routing set it through `forConfiguration()`.
            'configuration_hash' => hash('sha256', json_encode([
                'routing' => 'static',
                'not_found' => null,
                'redirects' => [],
            ], JSON_THROW_ON_ERROR)),
            'note' => null,
        ];
    }

    /**
     * Indicate that a reviewer approved this revision.
     */
    public function approved(): static
    {
        return $this->state(fn (): array => [
            'status' => ReleaseApproval::STATUS_APPROVED,
            'reviewed_by' => User::factory(),
            'reviewed_at' => now(),
        ]);
    }

    /**
     * Indicate that a reviewer refused this revision.
     */
    public function rejected(): static
    {
        return $this->state(fn (): array => [
            'status' => ReleaseApproval::STATUS_REJECTED,
            'reviewed_by' => User::factory(),
            'rejection_reason' => 'Belum siap dirilis.',
            'reviewed_at' => now(),
        ]);
    }
}
