<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = ucwords(fake()->unique()->word().' '.fake()->unique()->word());

        return [
            'user_id' => User::factory(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(1, 999999),
            'lock_version' => 0,
            'configuration' => ['routing' => 'static', 'not_found' => null],
            'suspended_at' => null,
            'suspension_reason' => null,
        ];
    }

    /**
     * Indicate that the project is suspended by an operator.
     */
    public function suspended(string $reason = 'Pelanggaran kebijakan.'): static
    {
        return $this->state(fn (): array => [
            'suspended_at' => now(),
            'suspension_reason' => $reason,
        ]);
    }

    /**
     * Indicate that the project serves as a single-page application.
     */
    public function spa(?string $notFoundDocument = '404.html'): static
    {
        return $this->state(fn (): array => [
            'configuration' => ['routing' => 'spa', 'not_found' => $notFoundDocument],
        ]);
    }
}
