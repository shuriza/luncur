<?php

namespace App\Models;

use Database\Factories\ProjectSlugFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reserved public slug. Kept separate from `projects.slug` so a renamed project
 * keeps its identity while the previous address stays out of circulation.
 *
 * @property string $slug
 * @property string $project_id
 */
#[Fillable(['slug', 'project_id'])]
class ProjectSlug extends Model
{
    /** @use HasFactory<ProjectSlugFactory> */
    use HasFactory;

    protected $primaryKey = 'slug';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
