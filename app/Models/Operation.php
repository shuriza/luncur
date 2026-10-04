<?php

namespace App\Models;

use Database\Factories\OperationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Idempotency ledger for state-changing operations.
 *
 * A repeated request carrying the same key returns the stored result instead of
 * performing the work twice. A different payload under the same key is rejected.
 *
 * @property string $id
 * @property string|null $project_id
 * @property int $actor_id
 * @property string $idempotency_key
 * @property string $action
 * @property string $fingerprint
 * @property string $status
 * @property array<string, mixed> $result
 */
#[Fillable(['project_id', 'actor_id', 'idempotency_key', 'action', 'fingerprint', 'status', 'result'])]
class Operation extends Model
{
    /** @use HasFactory<OperationFactory> */
    use HasFactory, HasUlids;

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    /** @return array{result: 'array'} */
    protected function casts(): array
    {
        return ['result' => 'array'];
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
}
