<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublishReleaseRequest;
use App\Http\Requests\StoreDeploymentRequest;
use App\Jobs\ProcessDeploymentJob;
use App\Models\Deployment;
use App\Models\Project;
use App\Services\DeploymentDiffService;
use App\Services\ProjectReleaseService;
use App\Services\SiteDeploymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DeploymentController extends Controller
{
    /**
     * How many recent revisions the compare page offers in its picker.
     *
     * Revisions are immutable and never deleted individually, so a busy project
     * accumulates thousands; loading all of them into a dropdown both cost a
     * full table read and was unusable. The selected base is added explicitly
     * when it falls outside this window.
     */
    private const COMPARE_OPTION_LIMIT = 100;

    public function __construct(
        private SiteDeploymentService $deployments,
        private ProjectReleaseService $releases,
        private DeploymentDiffService $diff,
    ) {}

    /**
     * Line diff for one file between two revisions of the same project.
     * Untrusted content is returned as data, never as markup.
     */
    public function diff(Request $request, Project $project, Deployment $deployment): Response
    {
        Gate::authorize('view', $project);
        abort_unless($deployment->project_id === $project->id, 404);

        $validated = $request->validate([
            'base' => ['required', 'string', 'ulid'],
            'path' => ['required', 'string', 'max:512'],
        ]);

        $base = $project->deployments()->whereKey($validated['base'])->first();
        abort_unless($base instanceof Deployment, 404);

        return Inertia::render('projects/diff', [
            'project' => ['id' => $project->id, 'name' => $project->name, 'slug' => $project->slug],
            'baseId' => $base->id,
            'targetId' => $deployment->id,
            'diff' => $this->diff->diff($project, $base, $deployment, $validated['path']),
        ]);
    }

    public function store(StoreDeploymentRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        // A queued upload returns before the archive is unpacked, so the revision
        // is reserved now and reports `processing` until a worker finishes it.
        if ((bool) config('luncur.queue_deployments')) {
            dispatch(ProcessDeploymentJob::dispatchUpload(
                project: $project,
                actor: $request->user(),
                upload: $request->validated('upload'),
                expectedVersion: $request->expectedVersion(),
            ));

            return back()->with('success', 'Revisi sedang disiapkan di latar belakang.');
        }

        $this->deployments->deployUpload(
            project: $project,
            actor: $request->user(),
            upload: $request->validated('upload'),
            expectedVersion: $request->expectedVersion(),
        );

        return back()->with('success', 'Revisi baru disimpan sebagai ruang kerja. Publikasikan bila sudah siap.');
    }

    public function publish(PublishReleaseRequest $request, Project $project, Deployment $deployment): RedirectResponse
    {
        Gate::authorize('publish', $project);

        $this->releases->publish(
            project: $project,
            actor: $request->user(),
            deployment: $deployment,
            configuration: $request->servingConfiguration(),
            expectedVersion: $request->expectedVersion(),
            note: $request->validated('note'),
        );

        return back()->with('success', 'Revisi dipublikasikan.');
    }

    public function unpublish(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('publish', $project);

        // `?: null` swallowed a legitimate 0, so a client that had only ever
        // seen the initial version could not express that, and its unpublish
        // silently skipped the staleness check.
        $version = $request->has('base_version') ? $request->integer('base_version') : null;

        $this->releases->unpublish($project, $request->user(), $version);

        return back()->with('success', 'Website dinonaktifkan dari publik.');
    }

    /**
     * Restore a historical snapshot into the working space as a new revision.
     */
    public function restore(Request $request, Project $project, Deployment $deployment): RedirectResponse
    {
        Gate::authorize('update', $project);

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:0'],
            'paths' => ['nullable', 'array', 'max:2000'],
            'paths.*' => ['string', 'max:512'],
        ]);

        $paths = $validated['paths'] ?? null;

        $this->releases->restoreToWorking(
            project: $project,
            actor: $request->user(),
            source: $deployment,
            paths: $paths === [] ? null : $paths,
            expectedVersion: $validated['base_version'] ?? null,
        );

        return back()->with('success', 'Snapshot dipulihkan ke ruang kerja.');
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
                    'path' => $new === null ? $old->path : $new->path,
                    'status' => $status,
                    'beforeSize' => $old?->size,
                    'afterSize' => $new?->size,
                    'beforeSha' => $old?->sha256,
                    'afterSha' => $new?->sha256,
                ];
            }
        }

        $options = $project->deployments()->latest('id')
            ->limit(self::COMPARE_OPTION_LIMIT)
            ->get(['id', 'source', 'published_at'])
            ->map(fn (Deployment $item): array => [
                'id' => $item->id,
                'source' => $item->source,
                'publishedAt' => $item->published_at->toIso8601String(),
                'isCurrent' => $item->id === $project->working_deployment_id,
            ])
            ->all();

        // The selected base must be selectable even when it predates the window.
        if (! in_array($base->id, array_column($options, 'id'), true)) {
            $options[] = [
                'id' => $base->id,
                'source' => $base->source,
                'publishedAt' => $base->published_at->toIso8601String(),
                'isCurrent' => $base->id === $project->working_deployment_id,
            ];
        }

        return Inertia::render('projects/compare', [
            'project' => ['id' => $project->id, 'name' => $project->name, 'slug' => $project->slug],
            'deployments' => array_values($options),
            'baseId' => $base->id,
            'targetId' => $deployment->id,
            'summary' => $summary,
            'changes' => $changes,
            // Restoring from this page is a mutation, so the page needs the
            // version the visitor is looking at.
            'lockVersion' => $project->lock_version,
            'isWorkingTarget' => $deployment->id === $project->working_deployment_id,
        ]);
    }
}
