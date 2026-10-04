<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\DeploymentFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeploymentFile>
 */
class DeploymentFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'deployment_id' => Deployment::factory(),
            'path' => 'index.html',
            'mime_type' => 'text/html',
            'size' => 128,
            'sha256' => hash('sha256', fake()->unique()->uuid()),
            'editable' => true,
        ];
    }

    /**
     * Indicate that the file is binary and cannot be edited in the browser.
     */
    public function binary(): static
    {
        return $this->state(fn (): array => [
            'mime_type' => 'image/png',
            'editable' => false,
        ]);
    }
}
