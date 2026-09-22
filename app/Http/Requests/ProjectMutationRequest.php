<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Base request for project mutations that must detect a stale working copy.
 *
 * `base_version` is the project lock version the client last saw. Omitting it is
 * allowed for non-interactive callers, but the dashboard always sends it.
 */
abstract class ProjectMutationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function expectedVersion(): ?int
    {
        $value = $this->input('base_version');

        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function versionRules(): array
    {
        return ['base_version' => ['nullable', 'integer', 'min:0']];
    }
}
