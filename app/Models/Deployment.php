<?php

namespace App\Models;

use Database\Factories\DeploymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'actor_id',
    'source',
    'original_name',
    'idempotency_key',
    'idempotency_fingerprint',
    'file_count',
    'total_size',
    'reserved_size',
    'status',
    'failure_reason',
    'heartbeat_at',
    'note',
    'published_at',
])]
class Deployment extends Model
{
    /** @use HasFactory<DeploymentFactory> */
    use HasFactory, HasUlids;

    /**
     * A revision is created before its files exist, so a long upload has a
     * visible state and its space is reserved while it runs.
     */
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    /**
     * The precise shape matters: it is what tells static analysis that
     * `published_at` and `heartbeat_at` are dates, not raw column strings.
     *
     * @return array{
     *     published_at: 'datetime',
     *     heartbeat_at: 'datetime',
     *     file_count: 'integer',
     *     total_size: 'integer',
     *     reserved_size: 'integer',
     * }
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'file_count' => 'integer',
            'total_size' => 'integer',
            'reserved_size' => 'integer',
        ];
    }

    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return HasMany<DeploymentFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(DeploymentFile::class);
    }

    /** @return HasMany<DeploymentWebhookDelivery, $this> */
    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(DeploymentWebhookDelivery::class);
    }
}
