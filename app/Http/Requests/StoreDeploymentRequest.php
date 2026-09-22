<?php

namespace App\Http\Requests;

use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Http\FormRequest;

class StoreDeploymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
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
