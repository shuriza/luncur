<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TrashController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $projects = $request->user()->projects()
            ->onlyTrashed()
            ->with('workingDeployment')
            ->latest('deleted_at')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('trash/index', [
            'projects' => $projects->through(function (Project $project): array {
                $working = $project->workingDeployment;

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'slug' => $project->slug,
                    'fileCount' => $working === null ? 0 : $working->file_count,
                    'totalSize' => $working === null ? 0 : $working->total_size,
                    'deletedAt' => $project->deleted_at?->toIso8601String(),
                    'purgeAfter' => $project->deleted_at
                        ?->addDays((int) config('luncur.trash_days', 7))
                        ->toIso8601String(),
                ];
            }),
        ]);
    }
}
