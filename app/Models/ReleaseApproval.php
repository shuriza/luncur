<?php

namespace App\Models;

use Database\Factories\ReleaseApprovalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A request to publish one revision, and the decision on it.
 *
 * The approval is bound to the revision *and* to the serving configuration
 * that was asked for. Both matter: approving revision X says nothing about
 * revision Y, and approving a publish with SPA routing does not authorise
 * publishing that same revision with different routing.
 *
 * @property string $id
 * @property string $project_id
 * @property string $deployment_id
 * @property int|null $requested_by
 * @property int|null $reviewed_by
 * @property string $status
 * @property string $configuration_hash
 * @property string|null $note
 * @property string|null $rejection_reason
 * @property Carbon|null $reviewed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['project_id', 'deployment_id', 'requested_by', 'status', 'configuration_hash', 'note'])]
class ReleaseApproval extends Model
{
    /** @use HasFactory<ReleaseApprovalFactory> */
    use HasFactory, HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** @return array{reviewed_at: 'datetime'} */
    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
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

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }
}
