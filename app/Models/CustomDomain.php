<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Custom host attached to a project.
 *
 * The record is created in `pending` state and only becomes `active` after DNS
 * ownership is proven and a certificate has been issued by real infrastructure.
 * Nothing here fakes DNS or TLS.
 *
 * @property string $id
 * @property string $project_id
 * @property string $host
 * @property string $verification_token
 * @property string $status
 * @property Carbon|null $verified_at
 * @property Carbon|null $certificate_issued_at
 */
#[Fillable(['project_id', 'host', 'verification_token'])]
class CustomDomain extends Model
{
    use HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    /** @return array{verified_at: 'datetime', certificate_issued_at: 'datetime'} */
    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'certificate_issued_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * The DNS record a user must publish to prove ownership.
     *
     * @return array{type: string, name: string, value: string}
     */
    public function verificationRecord(): array
    {
        return [
            'type' => 'TXT',
            'name' => '_luncur-verification.'.$this->host,
            'value' => 'luncur-verify='.$this->verification_token,
        ];
    }
}
