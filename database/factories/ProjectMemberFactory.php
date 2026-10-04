<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectMember>
 */
class ProjectMemberFactory extends Factory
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
            'user_id' => User::factory(),
            'role' => ProjectMember::ROLE_EDITOR,
        ];
    }

    public function admin(): static
    {
        return $this->state(fn (): array => [
            'role' => ProjectMember::ROLE_ADMIN,
        ]);
    }

    public function editor(): static
    {
        return $this->state(fn (): array => [
            'role' => ProjectMember::ROLE_EDITOR,
        ]);
    }

    public function viewer(): static
    {
        return $this->state(fn (): array => [
            'role' => ProjectMember::ROLE_VIEWER,
        ]);
    }

    /**
     * Attach the membership to a specific project instead of creating one.
     */
    public function forProject(Project $project): static
    {
        return $this->state(fn (): array => [
            'project_id' => $project->id,
        ]);
    }
}
