<?php

namespace App\Http\Requests;

use App\Models\ScheduledPublication;
use Illuminate\Validation\Rules\Date;

/**
 * Scheduling a publication for a later time.
 *
 * `publish_at` is required and must be in the future: the whole point of the
 * request is to publish later, so a missing or past time is not a default to
 * fill in — it is a different operation (publish now) that already has a route.
 */
class ScheduleReleaseRequest extends ProjectMutationRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->versionRules(),
            'publish_at' => [
                'required',
                'date_format:Y-m-d\TH:i',
                (new Date)->after(now())
                    ->before(now()->addDays(ScheduledPublication::MAX_HORIZON_DAYS)),
            ],
            'note' => ['nullable', 'string', 'max:500'],
            'configuration' => ['nullable', 'array'],
            'configuration.routing' => ['nullable', 'string', 'in:static,spa'],
            'configuration.not_found' => ['nullable', 'string', 'max:512'],
            'configuration.redirects' => ['sometimes', 'array', 'list', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'publish_at.required' => 'Waktu publikasi wajib diisi.',
            'publish_at.date_format' => 'Format waktu publikasi tidak dikenali.',
        ];
    }
}
