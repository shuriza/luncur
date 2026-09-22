<?php

namespace App\Http\Requests;

use App\Services\SiteDeploymentService;

class UpdateDeploymentFileRequest extends ProjectMutationRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...$this->versionRules(),
            'content' => ['present', 'string', 'max:'.SiteDeploymentService::MAX_EDIT_BYTES],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('content') && $this->input('content') === null) {
            $this->merge(['content' => '']);
        }
    }
}
