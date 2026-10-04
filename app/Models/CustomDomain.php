<?php

namespace App\Models;

use Database\Factories\CustomDomainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Custom host attached to a project.
 *
 * The record is created `pending` and becomes `verified` once DNS ownership is
 * proven. Certificate issuance happens in real infrastructure and writes
 * nothing here, so `verified` is the last state this application can reach.
 * Nothing here fakes DNS or TLS.
 *
 * @property string $id
 * @property string $project_id
 * @property string $host
 * @property string $verification_token
 * @property string $status
 * @property Carbon|null $verified_at
 */
#[Fillable(['project_id', 'host', 'verification_token'])]
class CustomDomain extends Model
{
    /** @use HasFactory<CustomDomainFactory> */
    use HasFactory, HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    /** @return array{verified_at: 'datetime'} */
    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Whether this host may serve content.
     *
     * Ownership is proven by the TXT record, which is what `verified` records.
     * Anything else — `pending` — must not serve, or claiming a hostname would
     * be as good as owning it.
     */
    public function isServed(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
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

    public function challengeToken(): string
    {
        return hash('sha256', $this->verification_token);
    }

    public function originUrl(?string $path = null): string
    {
        $suffix = $path === null || $path === '' ? '/' : '/'.ltrim($path, '/');

        return 'https://'.$this->host.$suffix;
    }

    /** @return array{type: string, name: string, value: string|null} */
    public function customVerificationRecord(): array
    {
        return [
            'type' => 'CNAME',
            'name' => $this->host,
            'value' => config('luncur.custom_domain_target'),
        ];
    }

    /** @return array{type: string, name: string, value: string|null} */
    public function safeVerificationRecord(): array
    {
        return $this->status === self::STATUS_PENDING
            ? $this->verificationRecord()
            : ['type' => 'TXT', 'name' => '_luncur-verification.'.$this->host, 'value' => null];
    }
}
