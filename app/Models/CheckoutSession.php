<?php

namespace App\Models;

use Database\Factories\CheckoutSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A checkout started with a payment provider.
 *
 * The provider identifies a payment by its own reference, which we choose and
 * send. Recording the reference here — bound to the account and the plan — is
 * what lets a callback be resolved to an account without the caller naming one.
 *
 * @property string $id
 * @property int $user_id
 * @property string $provider
 * @property string $ref_id
 * @property string $plan
 * @property int $amount
 * @property string $status
 * @property string|null $provider_reference
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $paid_at
 * @property Carbon|null $expires_at
 */
#[Fillable(['user_id', 'provider', 'ref_id', 'plan', 'amount', 'status', 'provider_reference', 'payload', 'paid_at', 'expires_at'])]
class CheckoutSession extends Model
{
    /** @use HasFactory<CheckoutSessionFactory> */
    use HasFactory, HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_EXPIRED = 'expired';

    /** @return array{paid_at: 'datetime', expires_at: 'datetime', amount: 'integer', payload: 'array'} */
    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'amount' => 'integer',
            'payload' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
