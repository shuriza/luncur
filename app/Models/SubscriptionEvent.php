<?php

namespace App\Models;

use Database\Factories\SubscriptionEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A webhook event that has already been applied.
 *
 * The provider's event id is stored under a unique index, so a redelivered
 * event is recognised and skipped. This is what makes webhook handling
 * idempotent: the effect is applied once, no matter how many times the event
 * arrives.
 *
 * @property string $id
 * @property string $provider
 * @property string $event_id
 */
#[Fillable(['provider', 'event_id', 'processed_at'])]
class SubscriptionEvent extends Model
{
    /** @use HasFactory<SubscriptionEventFactory> */
    use HasFactory, HasUlids;

    /** @return array{processed_at: 'datetime'} */
    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
