<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\DeploymentFile;
use App\Models\Project;
use App\Models\Release;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\SiteReadinessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function __construct(
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
        private SiteReadinessService $readiness,
    ) {}

    public function store(StoreProjectRequest $request): RedirectResponse
    {
        Gate::authorize('create', Project::class);
        $validated = $request->validated();

        $project = $this->projects->create(
            owner: $request->user(),
            name: $validated['name'],
            slug: $validated['slug'] ?? null,
        );

        try {
            $this->deployments->deployUpload(
                project: $project,
                actor: $request->user(),
                upload: $validated['upload'],
                expectedVersion: $project->lock_version,
            );
        } catch (\Throwable $exception) {
            $this->deployments->deleteProjectFiles($project);
            $this->projects->purge($project);
            throw $exception;
        }

        return redirect()
            ->route('projects.show', $project)
            ->with('success', 'Website tersimpan sebagai draft. Periksa dulu, lalu publikasikan.');
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        $working = $project->workingDeployment;

        $project->load([
            'workingDeployment.files' => fn ($query) => $query->orderBy('path'),
            'publishedRelease.deployment',
        ]);

        $selectedFile = $this->selectedFile($request, $working);
        $content = null;

        if ($selectedFile?->editable && $working !== null) {
            $absolute = $this->deployments->directory($project, $working)
                .DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $selectedFile->path);
            $content = File::get($absolute);
        }

        $historyPage = max(1, (int) $request->query('history_page', 1));
        $deployments = $project->deployments()
            ->with('actor:id,name')
            ->latest('published_at')
            ->paginate(15, ['*'], 'history_page', $historyPage)
            ->withQueryString();

        return Inertia::render('projects/show', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'lockVersion' => $project->lock_version,
                'isPublished' => $project->isPublished(),
                'isSuspended' => $project->isSuspended(),
                'suspensionReason' => $project->suspension_reason,
                'publicUrl' => $project->publicUrl(),
                'previewUrl' => route('projects.preview', $project),
                'workingDeploymentId' => $project->working_deployment_id,
                'publishedRelease' => $this->releaseSummary($project->publishedRelease),
                'configuration' => $project->servingConfiguration(),
                'updatedAt' => $project->updated_at?->toIso8601String(),
            ],
            'files' => $working?->files->map(fn (DeploymentFile $file): array => [
                'id' => $file->id,
                'path' => $file->path,
                'mimeType' => $file->mime_type,
                'size' => $file->size,
                'editable' => $file->editable,
            ])->values() ?? [],
            'selectedFile' => $selectedFile ? [
                'id' => $selectedFile->id,
                'path' => $selectedFile->path,
                'content' => $content,
                'editable' => $selectedFile->editable,
            ] : null,
            'deployments' => $deployments->through(fn (Deployment $deployment): array => [
                'id' => $deployment->id,
                'source' => $deployment->source,
                'originalName' => $deployment->original_name,
                'note' => $deployment->note,
                'fileCount' => $deployment->file_count,
                'totalSize' => $deployment->total_size,
                'status' => $deployment->status,
                'failureReason' => $deployment->failure_reason,
                'publishedAt' => $deployment->published_at->toIso8601String(),
                'actor' => $deployment->actor?->name,
                'isWorking' => $deployment->id === $project->working_deployment_id,
                'isPublished' => $deployment->id === $project->publishedRelease?->deployment_id,
            ]),
            'activity' => ActivityEvent::query()
                ->where('project_id', $project->id)
                ->with('actor:id,name')
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (ActivityEvent $event): array => [
                    'id' => $event->id,
                    'action' => $event->action,
                    'details' => $event->details,
                    'actor' => $event->actor?->name,
                    'createdAt' => $event->created_at?->toIso8601String(),
                ]),
            'shares' => $project->previewShares()
                ->with('deployment:id,file_count')
                ->latest('created_at')
                ->limit(25)
                ->get()
                ->map(fn ($share): array => [
                    'id' => $share->id,
                    'label' => $share->label,
                    'deploymentId' => $share->deployment_id,
                    'status' => $share->status(),
                    'expiresAt' => $share->expires_at?->toIso8601String(),
                    'accessCount' => $share->access_count,
                    'lastAccessedAt' => $share->last_accessed_at?->toIso8601String(),
                ]),
            'domains' => $project->customDomains()
                ->orderBy('host')
                ->get()
                ->map(fn ($domain): array => [
                    'id' => $domain->id,
                    'host' => $domain->host,
                    'status' => $domain->status,
                    'verificationRecord' => $domain->verificationRecord(),
                    'verifiedAt' => $domain->verified_at?->toIso8601String(),
                    'lastError' => $domain->last_error,
                ]),
            'readiness' => $working === null ? null : $this->readiness->report($working),
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $validated = $request->validated();

        if (array_key_exists('slug', $validated) && $validated['slug'] !== $project->slug) {
            $this->projects->rename($project, $validated['slug'], $request->expectedVersion());
            $project->refresh();
        }

        if (array_key_exists('name', $validated) && $validated['name'] !== $project->name) {
            $project->update(['name' => $validated['name']]);
        }

        return redirect()->route('projects.show', $project)->with('success', 'Pengaturan proyek disimpan.');
    }

    /**
     * Move a project to the trash. Files stay until an explicit purge.
     */
    public function destroy(Project $project): RedirectResponse
    {
        Gate::authorize('delete', $project);
        $project->delete();

        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => request()->user()?->id,
            'action' => 'trashed',
            'details' => [],
        ]);

        return redirect()->route('dashboard')->with('success', 'Proyek dipindahkan ke sampah dan tidak lagi dilayani publik.');
    }

    public function restore(Project $project): RedirectResponse
    {
        Gate::authorize('restore', $project);
        $project->restore();

        return redirect()->route('dashboard')->with('success', 'Proyek dipulihkan.');
    }

    public function purge(Project $project): RedirectResponse
    {
        Gate::authorize('forceDelete', $project);

        $this->deployments->deleteProjectFiles($project);
        $this->projects->purge($project);

        return redirect()->route('dashboard')->with('success', 'Proyek dihapus permanen.');
    }

    public function duplicate(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('view', $project);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        $copy = $this->projects->duplicate($project, $request->user(), $validated['name']);

        return redirect()
            ->route('projects.show', $copy)
            ->with('success', 'Proyek diduplikasi sebagai draft baru.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function releaseSummary(?Release $release): ?array
    {
        if ($release === null) {
            return null;
        }

        return [
            'id' => $release->id,
            'deploymentId' => $release->deployment_id,
            'action' => $release->action,
            'note' => $release->note,
            'configuration' => $release->configuration,
            'publishedAt' => $release->created_at?->toIso8601String(),
        ];
    }

    private function selectedFile(Request $request, ?Deployment $working): ?DeploymentFile
    {
        if ($working === null) {
            return null;
        }

        $requestedId = $request->integer('file');
        if ($requestedId > 0) {
            $selected = $working->files->firstWhere('id', $requestedId);
            if ($selected instanceof DeploymentFile) {
                return $selected;
            }
        }

        return $working->files->firstWhere('path', 'index.html')
            ?? $working->files->firstWhere('editable', true)
            ?? $working->files->first();
    }
}
