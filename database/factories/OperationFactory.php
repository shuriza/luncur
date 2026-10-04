<?php

namespace Database\Factories;

use App\Models\Operation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Operation>
 */
class OperationFactory extends Factory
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
            'idempotency_key' => fake()->unique()->uuid(),
            'action' => 'deploy',
            'fingerprint' => hash('sha256', fake()->unique()->uuid()),
            'status' => Operation::STATUS_SUCCEEDED,
            'result' => [],
        ];
    }

    /**
     * Indicate that the operation failed.
     */
    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => Operation::STATUS_FAILED,
        ]);
    }
}
