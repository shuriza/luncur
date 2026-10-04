<?php

namespace App\Models;

use Database\Factories\ReleaseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable record of what a project served publicly at a point in time.
 *
 * @property string $id
 * @property string $project_id
 * @property string $deployment_id
 * @property int|null $actor_id
 * @property array{routing: string, not_found: string|null, redirects?: list<array{from: string, to: string, status: int}>} $configuration
 * @property string $action
 * @property string|null $note
 */
#[Fillable(['deployment_id', 'actor_id', 'configuration', 'action', 'note'])]
class Release extends Model
{
    /** @use HasFactory<ReleaseFactory> */
    use HasFactory, HasUlids;

    /** @return array{configuration: 'array'} */
    protected function casts(): array
    {
        return ['configuration' => 'array'];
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
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function routing(): string
    {
        return ($this->configuration['routing'] ?? 'static') === 'spa' ? 'spa' : 'static';
    }

    public function notFoundDocument(): ?string
    {
        /** @var mixed $document */
        $document = $this->configuration['not_found'] ?? null;

        return is_string($document) && $document !== '' ? $document : null;
    }
}
