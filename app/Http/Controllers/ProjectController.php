<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Models\DeploymentFile;
use App\Models\Project;
use App\Services\SiteDeploymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function __construct(private SiteDeploymentService $deployments) {}

    public function store(StoreProjectRequest $request): RedirectResponse
    {
        Gate::authorize('create', Project::class);
        $validated = $request->validated();
        $slug = $this->uniqueSlug($validated['slug'] ?? $validated['name']);

        $project = $request->user()->projects()->create([
            'name' => $validated['name'],
            'slug' => $slug,
            'is_published' => true,
        ]);

        try {
            $this->deployments->deployUpload($project, $request->user(), $validated['upload']);
        } catch (\Throwable $exception) {
            $project->delete();
            throw $exception;
        }

        return redirect()->route('projects.show', $project)->with('success', 'Website berhasil diluncurkan.');
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        $project->load([
            'currentDeployment.files' => fn ($query) => $query->orderBy('path'),
            'deployments' => fn ($query) => $query->with('actor:id,name')->latest('published_at'),
        ]);

        $selectedFile = $this->selectedFile($request, $project);
        $content = null;

        if ($selectedFile?->editable && $project->currentDeployment) {
            $absolute = $this->deployments->directory($project, $project->currentDeployment)
                .DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $selectedFile->path);
            $content = File::get($absolute);
        }

        return Inertia::render('projects/show', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'isPublished' => $project->is_published,
                'publicUrl' => url('/s/'.$project->slug.'/'),
                'previewUrl' => route('projects.preview', $project),
                'currentDeploymentId' => $project->current_deployment_id,
                'updatedAt' => $project->updated_at?->toIso8601String(),
            ],
            'files' => $project->currentDeployment?->files->map(fn (DeploymentFile $file): array => [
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
            'deployments' => $project->deployments->map(fn ($deployment): array => [
                'id' => $deployment->id,
                'source' => $deployment->source,
                'originalName' => $deployment->original_name,
                'fileCount' => $deployment->file_count,
                'totalSize' => $deployment->total_size,
                'publishedAt' => $deployment->published_at->toIso8601String(),
                'actor' => $deployment->actor?->name,
                'isCurrent' => $deployment->id === $project->current_deployment_id,
            ])->values(),
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $project->update($request->validated());

        return redirect()->route('projects.show', $project)->with('success', 'Pengaturan proyek disimpan.');
    }

    public function destroy(Project $project): RedirectResponse
    {
        Gate::authorize('delete', $project);
        $project->delete();
        $this->deployments->deleteProjectFiles($project);

        return redirect()->route('dashboard')->with('success', 'Proyek dihapus.');
    }

    private function selectedFile(Request $request, Project $project): ?DeploymentFile
    {
        if (! $project->currentDeployment) {
            return null;
        }

        $requestedId = $request->integer('file');
        if ($requestedId > 0) {
            $selected = $project->currentDeployment->files->firstWhere('id', $requestedId);
            if ($selected) {
                return $selected;
            }
        }

        return $project->currentDeployment->files->firstWhere('path', 'index.html')
            ?? $project->currentDeployment->files->firstWhere('editable', true)
            ?? $project->currentDeployment->files->first();
    }

    private function uniqueSlug(string $value): string
    {
        $base = Str::slug($value) ?: 'website';
        $base = Str::limit($base, 72, '');
        $slug = $base;
        $counter = 2;

        while (Project::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
