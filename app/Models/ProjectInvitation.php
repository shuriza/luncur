<?php

namespace App\Models;

use Database\Factories\ProjectInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property string $project_id @property string $email @property string $role @property string $token_hash @property Carbon $expires_at @property Carbon|null $accepted_at @property Carbon|null $revoked_at */
#[Fillable(['project_id', 'created_by', 'email', 'role', 'token_hash', 'expires_at'])]
class ProjectInvitation extends Model
{
    /** @use HasFactory<ProjectInvitationFactory> */
    use HasFactory, HasUlids;

    protected $table = 'project_invitations';

    /** @return array{expires_at: 'datetime', accepted_at: 'datetime', revoked_at: 'datetime'} */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
