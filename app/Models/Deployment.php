<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['actor_id', 'source', 'original_name', 'file_count', 'total_size', 'published_at'])]
class Deployment extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(DeploymentFile::class);
    }
}
