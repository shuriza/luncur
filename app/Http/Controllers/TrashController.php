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
            // The account quota charges every immutable revision, so the page
            // has to sum all of them too — reporting only the working copy
            // understates what emptying the trash would actually free.
            ->withSum('deployments as revision_files', 'file_count')
            ->withSum('deployments as revision_bytes', 'total_size')
            ->latest('deleted_at')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('trash/index', [
            'projects' => $projects->through(function (Project $project): array {
                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'slug' => $project->slug,
                    'fileCount' => (int) ($project->getAttribute('revision_files') ?? 0),
                    'totalSize' => (int) ($project->getAttribute('revision_bytes') ?? 0),
                    'deletedAt' => $project->deleted_at?->toIso8601String(),
                    'purgeAfter' => $project->deleted_at
                        ?->addDays((int) config('luncur.trash_days', 7))
                        ->toIso8601String(),
                ];
            }),
        ]);
    }
}
