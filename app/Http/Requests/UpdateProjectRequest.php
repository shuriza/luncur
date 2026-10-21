<?php

namespace App\Http\Requests;

use App\Services\ProjectService;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends ProjectMutationRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->versionRules(),
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'slug' => [
                'sometimes', 'required', 'string', 'max:80', 'alpha_dash:ascii',
                Rule::notIn(ProjectService::RESERVED_SLUGS),
                Rule::unique('projects', 'slug')->ignore($this->route('project')),
                Rule::unique('project_slugs', 'slug')->ignore($this->route('project'), 'project_id'),
            ],
            // Opt-in review gate. Only owner/admin reach this controller
            // (`manageSettings`), the same boundary that decides who may
            // approve a request.
            'requires_release_approval' => ['sometimes', 'boolean'],
        ];
    }
}
