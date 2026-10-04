<?php

namespace App\Models;

use Database\Factories\PreviewShareFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Revocable, revision-pinned read-only preview link.
 *
 * Only a hash of the token is stored, so the raw link cannot be recovered from
 * the database. A share always points at one immutable deployment.
 *
 * @property string $id
 * @property string $project_id
 * @property string $deployment_id
 * @property int|null $created_by
 * @property string $token_hash
 * @property string|null $label
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property int $access_count
 */
#[Fillable(['project_id', 'deployment_id', 'created_by', 'token_hash', 'label', 'expires_at'])]
class PreviewShare extends Model
{
    /** @use HasFactory<PreviewShareFactory> */
    use HasFactory, HasUlids;

    /** @return array{expires_at: 'datetime', revoked_at: 'datetime', last_accessed_at: 'datetime'} */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_accessed_at' => 'datetime',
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

    public function isUsable(): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    public function status(): string
    {
        if ($this->revoked_at !== null) {
            return 'revoked';
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return 'expired';
        }

        return 'active';
    }
}
