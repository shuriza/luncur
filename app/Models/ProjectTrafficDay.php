<?php

namespace App\Models;

use App\Services\ProjectTrafficService;
use Database\Factories\ProjectTrafficDayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aggregated public page views for one project, on one UTC day, for one path.
 *
 * The table existed without a model: every read and write went through the
 * query builder in {@see ProjectTrafficService}. That worked, but
 * it meant the table had no schema-level description of what a row is, no
 * factory, and no place to hang retention. The model is the row; the service
 * still owns the aggregation queries.
 *
 * @property string $project_id
 * @property string $day
 * @property string $path
 * @property int $views
 */
#[Fillable(['project_id', 'day', 'path', 'views'])]
class ProjectTrafficDay extends Model
{
    /** @use HasFactory<ProjectTrafficDayFactory> */
    use HasFactory;

    protected $table = 'project_traffic_days';

    public $timestamps = false;

    /** @return array{views: 'integer'} */
    protected function casts(): array
    {
        return ['views' => 'integer'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
