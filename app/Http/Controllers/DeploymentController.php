<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDeploymentRequest;
use App\Models\Deployment;
use App\Models\Project;
use App\Services\SiteDeploymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DeploymentController extends Controller
{
    public function __construct(private SiteDeploymentService $deployments) {}

    public function store(StoreDeploymentRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $this->deployments->deployUpload($project, $request->user(), $request->validated('upload'));

        return back()->with('success', 'Revisi baru berhasil dipublikasikan.');
    }

    public function rollback(Project $project, Deployment $deployment): RedirectResponse
    {
        Gate::authorize('update', $project);
        $this->deployments->rollback($project, $deployment);

        return back()->with('success', 'Deployment terpilih kembali aktif.');
    }

    public function download(Project $project, Deployment $deployment): BinaryFileResponse
    {
        Gate::authorize('view', $project);
        $archive = $this->deployments->exportArchive($project, $deployment);

        return response()->download($archive, $project->slug.'-'.$deployment->id.'.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate()->deleteFileAfterSend(true);
    }

    public function compare(Request $request, Project $project, Deployment $deployment): Response
    {
        Gate::authorize('view', $project);
        abort_unless($deployment->project_id === $project->id, 404);
        $baseId = $request->query('base');
        abort_unless($baseId === null || is_string($baseId), 404);
        $base = $baseId !== null
            ? $project->deployments()->findOrFail($baseId)
            : ($project->deployments()->where('id', '<', $deployment->id)->latest('id')->first() ?? $deployment);

        $before = $base->files()->get(['path', 'size', 'sha256'])->keyBy('path');
        $after = $deployment->files()->get(['path', 'size', 'sha256'])->keyBy('path');
        $paths = $before->keys()->merge($after->keys())->uniqueStrict()->sort(SORT_STRING);
        $summary = ['added' => 0, 'modified' => 0, 'removed' => 0, 'unchanged' => 0];
        $changes = [];

        foreach ($paths as $path) {
            $old = $before->get($path);
            $new = $after->get($path);
            $status = match (true) {
                $old === null => 'added',
                $new === null => 'removed',
                $old->sha256 !== $new->sha256 => 'modified',
                default => 'unchanged',
            };
            $summary[$status]++;

            if ($status !== 'unchanged') {
                $changes[] = [
                    'path' => $new?->path ?? $old->path,
                    'status' => $status,
                    'beforeSize' => $old?->size,
                    'afterSize' => $new?->size,
                ];
            }
        }

        return Inertia::render('projects/compare', [
            'project' => ['name' => $project->name, 'slug' => $project->slug],
            'deployments' => $project->deployments()->latest('id')
                ->get(['id', 'source', 'published_at'])
                ->map(fn (Deployment $item): array => [
                    'id' => $item->id,
                    'source' => $item->source,
                    'publishedAt' => $item->published_at->toIso8601String(),
                    'isCurrent' => $item->id === $project->current_deployment_id,
                ])->values(),
            'baseId' => $base->id,
            'targetId' => $deployment->id,
            'summary' => $summary,
            'changes' => $changes,
        ]);
    }
}
