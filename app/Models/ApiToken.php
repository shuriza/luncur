<?php

namespace App\Models;

use Database\Factories\ApiTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Scoped API credential.
 *
 * Only the hash is stored; the plaintext value is shown once at creation.
 *
 * @property string $id
 * @property int $user_id
 * @property string|null $project_id
 * @property string $name
 * @property string $token_hash
 * @property list<string> $scopes
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $last_used_at
 */
#[Fillable(['user_id', 'project_id', 'name', 'token_hash', 'scopes', 'expires_at'])]
class ApiToken extends Model
{
    /** @use HasFactory<ApiTokenFactory> */
    use HasFactory, HasUlids;

    public const SCOPE_DEPLOY = 'deploy';

    public const SCOPE_PUBLISH = 'publish';

    public const SCOPE_READ = 'read';

    /** @var list<string> */
    public const SCOPES = [self::SCOPE_READ, self::SCOPE_DEPLOY, self::SCOPE_PUBLISH];

    /** @return array{scopes: 'array', expires_at: 'datetime', revoked_at: 'datetime', last_used_at: 'datetime'} */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function isUsable(): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    public function allows(string $scope): bool
    {
        return $this->isUsable() && in_array($scope, $this->scopes, true);
    }

    public function coversProject(Project $project): bool
    {
        return $this->project_id === null || $this->project_id === $project->id;
    }
}
