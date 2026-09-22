<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $query = trim((string) $request->query('q', ''));

        $projects = $request->user()
            ->projects()
            ->with('currentDeployment')
            ->withCount('deployments')
            ->when($query !== '', fn ($builder) => $builder->where(function ($search) use ($query): void {
                $search->where('name', 'like', "%{$query}%")
                    ->orWhere('slug', 'like', "%{$query}%");
            }))
            ->latest('updated_at')
            ->get()
            ->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'isPublished' => $project->is_published,
                'publicUrl' => url('/s/'.$project->slug.'/'),
                'deploymentsCount' => $project->deployments_count,
                'fileCount' => $project->currentDeployment?->file_count ?? 0,
                'totalSize' => $project->currentDeployment?->total_size ?? 0,
                'updatedAt' => $project->updated_at?->toIso8601String(),
            ]);

        return Inertia::render('dashboard', [
            'projects' => $projects,
            'filters' => ['q' => $query],
            'stats' => [
                'projects' => $request->user()->projects()->count(),
                'published' => $request->user()->projects()->where('is_published', true)->count(),
                'deployments' => $request->user()->projects()->withCount('deployments')->get()->sum('deployments_count'),
            ],
        ]);
    }
}
