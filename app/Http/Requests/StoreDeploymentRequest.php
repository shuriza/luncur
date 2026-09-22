<?php

namespace App\Http\Requests;

use App\Services\SiteDeploymentService;

class StoreDeploymentRequest extends ProjectMutationRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...$this->versionRules(),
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
