<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDeploymentFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['content' => ['present', 'string']];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('content') && $this->input('content') === null) {
            $this->merge(['content' => '']);
        }
    }
}
