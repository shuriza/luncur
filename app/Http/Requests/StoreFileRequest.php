<?php

namespace App\Http\Requests;

use App\Services\SiteDeploymentService;

class StoreFileRequest extends ProjectMutationRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...$this->versionRules(),
            'path' => ['required', 'string', 'max:512'],
            'content' => ['present', 'nullable', 'string', 'max:'.SiteDeploymentService::MAX_EDIT_BYTES],
        ];
    }
}
