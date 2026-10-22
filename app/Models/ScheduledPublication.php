<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ScheduledPublicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A request to publish one revision at a future time.
 *
 * @property string $id
 * @property string $project_id
 * @property string $deployment_id
 * @property int|null $requested_by
 * @property Carbon $publish_at
 * @property string $status
 * @property array{routing: string, not_found: string|null, redirects?: list<array{from: string, to: string, status: int}>} $configuration
 * @property string|null $note
 * @property string|null $published_release_id
 * @property string|null $last_error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['project_id', 'deployment_id', 'requested_by', 'publish_at', 'status', 'configuration', 'note', 'published_release_id', 'last_error'])]
class ScheduledPublication extends Model
{
    /** @use HasFactory<ScheduledPublicationFactory> */
    use HasFactory, HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    /**
     * The furthest ahead a publication may be scheduled.
     *
     * A schedule is a promise the application has to keep indefinitely, so an
     * unbounded future date is a row that outlives the reason it existed.
     */
    public const MAX_HORIZON_DAYS = 366;

    /** @return array{publish_at: 'datetime', configuration: 'array'} */
    protected function casts(): array
    {
        return [
            'publish_at' => 'datetime',
            'configuration' => 'array',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Deployment, $this> */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<Release, $this> */
    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'published_release_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /** Whether the waiting time has passed. `last_error` does not hold it back. */
    public function isDue(CarbonInterface $now): bool
    {
        return $this->publish_at->lessThanOrEqualTo($now);
    }
}
