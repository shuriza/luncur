<?php

namespace App\Http\Requests;

use App\Services\SiteDeploymentService;
use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['nullable', 'string', 'max:80', 'alpha_dash:ascii', 'unique:projects,slug'],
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
