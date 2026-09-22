<?php

namespace App\Http\Requests;

use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends ProjectMutationRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->versionRules(),
            'name' => ['required', 'string', 'max:100'],
            'slug' => [
                'nullable', 'string', 'max:80', 'alpha_dash:ascii',
                Rule::notIn(ProjectService::RESERVED_SLUGS),
                Rule::unique('projects', 'slug'),
                Rule::unique('project_slugs', 'slug'),
            ],
            'upload' => [
                'required',
                'file',
                'extensions:html,htm,zip',
                'mimes:html,htm,zip,txt',
                'max:'.(int) (SiteDeploymentService::MAX_UPLOAD_BYTES / 1024),
            ],
        ];
    }
}
