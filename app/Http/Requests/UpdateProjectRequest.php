<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'slug' => [
                'required',
                'string',
                'max:80',
                'alpha_dash:ascii',
                Rule::unique('projects', 'slug')->ignore($this->route('project')),
            ],
            'is_published' => ['required', 'boolean'],
        ];
    }
}
