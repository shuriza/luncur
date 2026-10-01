<?php

namespace App\Http\Requests;

use App\Models\Deployment;
use App\Models\Project;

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
            'configuration.redirects' => ['sometimes', 'array', 'list', 'max:50'],
        ];
    }

    /**
     * The configuration to store with the new release.
     *
     * A publish that does not mention routing must not reset it: the dashboard
     * sends only a note and a version, so defaulting an absent key to `static`
     * would silently take a SPA site off SPA routing on the next publish.
     * Anything the client does send wins, and an explicit `not_found` is still
     * validated against the target revision by the release service.
     *
     * @return array{routing: string, not_found: string|null, redirects: list<array{from: string, to: string, status: int}>}
     */
    public function servingConfiguration(): array
    {
        /** @var array{routing?: string|null, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>} $configuration */
        $configuration = $this->validated('configuration') ?? [];

        $project = $this->route('project');
        $current = $project instanceof Project
            ? $project->servingConfiguration()
            : ['routing' => 'static', 'not_found' => null];

        $notFound = array_key_exists('not_found', $configuration)
            ? $configuration['not_found']
            : $this->inheritedNotFoundDocument($current['not_found']);

        return [
            'routing' => $configuration['routing'] ?? $current['routing'],
            'not_found' => $notFound,
            'redirects' => $configuration['redirects'] ?? $current['redirects'] ?? [],
        ];
    }

    /**
     * Carry the current 404 document over only if the target revision has it.
     *
     * An inherited path is not a user instruction, so a revision that happens
     * to drop that file should not make publishing fail; it just stops being
     * the 404 document.
     */
    private function inheritedNotFoundDocument(?string $document): ?string
    {
        if ($document === null) {
            return null;
        }

        $deployment = $this->route('deployment');

        if (! $deployment instanceof Deployment) {
            return null;
        }

        return $deployment->files()->where('path', $document)->exists() ? $document : null;
    }
}
