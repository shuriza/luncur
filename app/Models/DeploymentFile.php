<?php

namespace App\Models;

use Database\Factories\DeploymentFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['path', 'mime_type', 'size', 'sha256', 'editable'])]
class DeploymentFile extends Model
{
    /** @use HasFactory<DeploymentFileFactory> */
    use HasFactory;

    /** @return array{editable: 'boolean'} */
    protected function casts(): array
    {
        return ['editable' => 'boolean'];
    }

    /** @return BelongsTo<Deployment, $this> */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }
}
