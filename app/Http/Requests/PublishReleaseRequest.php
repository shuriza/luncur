<?php

namespace App\Http\Requests;

/**
 * Publishing a release requires an explicit target deployment, the serving
 * configuration to capture with it, and the version the user last saw.
 */
class PublishReleaseRequest extends ProjectMutationRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...$this->versionRules(),
            'note' => ['nullable', 'string', 'max:500'],
            'configuration' => ['nullable', 'array'],
            'configuration.routing' => ['nullable', 'string', 'in:static,spa'],
            'configuration.not_found' => ['nullable', 'string', 'max:512'],
        ];
    }

    /**
     * @return array{routing: string, not_found: string|null}
     */
    public function servingConfiguration(): array
    {
        /** @var array{routing?: string|null, not_found?: string|null} $configuration */
        $configuration = $this->validated('configuration') ?? [];

        return [
            'routing' => $configuration['routing'] ?? 'static',
            'not_found' => $configuration['not_found'] ?? null,
        ];
    }
}
