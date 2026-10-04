<?php

namespace App\Models;

use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Provider-neutral subscription state for one account.
 *
 * This application does not talk to a payment provider. It records what a
 * provider integration reports — status, period end, cancellation — under the
 * provider's own identifiers, so entitlement can be derived from payment state
 * without the domain model depending on any one provider.
 *
 * @property string $id
 * @property int $user_id
 * @property string $provider
 * @property string|null $customer_id
 * @property string|null $subscription_id
 * @property string $plan
 * @property string $status
 * @property Carbon|null $current_period_end
 * @property Carbon|null $grace_ends_at
 * @property Carbon|null $canceled_at
 */
#[Fillable(['user_id', 'provider', 'customer_id', 'subscription_id', 'plan', 'status', 'current_period_end', 'grace_ends_at', 'canceled_at'])]
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory, HasUlids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAST_DUE = 'past_due';

    public const STATUS_CANCELED = 'canceled';

    /** @return array{current_period_end: 'datetime', grace_ends_at: 'datetime', canceled_at: 'datetime'} */
    protected function casts(): array
    {
        return [
            'current_period_end' => 'datetime',
            'grace_ends_at' => 'datetime',
            'canceled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether this subscription still grants its plan.
     *
     * A cancellation keeps working until the period it was paid for ends. A
     * past-due payment keeps working through the grace window, then stops. Only
     * a genuinely lapsed subscription stops granting, so a slow webhook never
     * locks a paying customer out.
     */
    public function grantsEntitlement(): bool
    {
        if ($this->status === self::STATUS_ACTIVE) {
            return $this->current_period_end === null || $this->current_period_end->isFuture();
        }

        if ($this->status === self::STATUS_PAST_DUE) {
            return $this->grace_ends_at !== null && $this->grace_ends_at->isFuture();
        }

        if ($this->status === self::STATUS_CANCELED) {
            return $this->current_period_end !== null && $this->current_period_end->isFuture();
        }

        return false;
    }
}
