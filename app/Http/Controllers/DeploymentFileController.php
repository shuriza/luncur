<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFileRequest;
use App\Http\Requests\UpdateDeploymentFileRequest;
use App\Models\Deployment;
use App\Models\DeploymentFile;
use App\Models\Project;
use App\Services\SiteDeploymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * File mutations. Every operation produces a new immutable working revision;
 * nothing is edited in place and the published release is never touched.
 */
class DeploymentFileController extends Controller
{
    public function __construct(private SiteDeploymentService $deployments) {}

    public function store(StoreFileRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $validated = $request->validated();

        $deployment = $this->deployments->manageFile(
            project: $project,
            actor: $request->user(),
            expectedVersion: $request->expectedVersion(),
            operation: 'create',
            path: $validated['path'],
            content: $validated['content'] ?? '',
        );

        return $this->redirectToFile($project, $deployment, $validated['path']);
    }

    public function rename(Request $request, Project $project, DeploymentFile $file): RedirectResponse
    {
        Gate::authorize('update', $project);

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:0'],
            'path' => ['required', 'string', 'max:512'],
        ]);

        $deployment = $this->deployments->manageFile(
            project: $project,
            actor: $request->user(),
            expectedVersion: $validated['base_version'] ?? null,
            operation: 'rename',
            file: $file,
            path: $validated['path'],
        );

        return $this->redirectToFile($project, $deployment, $validated['path']);
    }

    public function destroy(Request $request, Project $project, DeploymentFile $file): RedirectResponse
    {
        Gate::authorize('update', $project);

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->deployments->manageFile(
            project: $project,
            actor: $request->user(),
            expectedVersion: $validated['base_version'] ?? null,
            operation: 'delete',
            file: $file,
        );

        return redirect()
            ->route('projects.show', $project)
            ->with('success', 'File dihapus pada revisi kerja baru.');
    }

    /**
     * Apply several file operations as a single atomic revision.
     */
    public function batch(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:0'],
            'operations' => ['required', 'array', 'min:1', 'max:200'],
            'operations.*.type' => ['required', 'string', 'in:create,rename,delete'],
            'operations.*.path' => ['required', 'string', 'max:512'],
            'operations.*.target' => ['nullable', 'string', 'max:512'],
            // The create path caps a single file at 2 MB; the batch endpoints
            // carry the same ceiling so an oversized body is rejected by
            // validation instead of after the whole request has been parsed.
            'operations.*.content' => ['nullable', 'string', 'max:'.SiteDeploymentService::MAX_EDIT_BYTES],
        ]);

        $deployment = $this->deployments->manageFiles(
            project: $project,
            actor: $request->user(),
            expectedVersion: $validated['base_version'] ?? null,
            operations: $validated['operations'],
        );

        return redirect()
            ->route('projects.show', $project)
            ->with('success', count($validated['operations']).' perubahan file disimpan sebagai satu revisi kerja.');
    }

    /**
     * Upload one or more binary assets (images, fonts, archives) as a single
     * revision. Text files keep going through the editor so they stay editable.
     */
    public function uploadAssets(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:0'],
            'directory' => ['nullable', 'string', 'max:400'],
            'assets' => ['required', 'array', 'min:1', 'max:50'],
            'assets.*' => [
                'required',
                'file',
                'max:'.(int) (SiteDeploymentService::MAX_UPLOAD_BYTES / 1024),
            ],
        ]);

        $directory = trim(str_replace('\\', '/', $validated['directory'] ?? ''), '/');

        $staged = [];
        $total = 0;

        foreach ($validated['assets'] as $file) {
            $name = $this->assetName((string) $file->getClientOriginalName());
            $path = $directory === '' ? $name : $directory.'/'.$name;

            // The batch ceiling is checked as each file is read, not after the
            // whole request has been buffered: the rules allow fifty files of
            // 15 MB each, so reading them all first would let one request hold
            // hundreds of megabytes of heap before rejecting it.
            $total += (int) $file->getSize();
            if ($total > SiteDeploymentService::MAX_UPLOAD_BYTES) {
                throw ValidationException::withMessages([
                    'assets' => 'Total ukuran aset melebihi batas 15 MB.',
                ]);
            }

            $contents = @file_get_contents($file->getRealPath());

            if (! is_string($contents)) {
                throw ValidationException::withMessages([
                    'assets' => "File {$name} tidak dapat dibaca.",
                ]);
            }

            // Two files cannot share one target path: the second write would
            // silently discard the first, while the flash message still counted
            // it as saved.
            if (array_key_exists($path, $staged)) {
                throw ValidationException::withMessages([
                    'assets' => "Ada dua berkas yang menuju path {$path}. Ganti nama salah satunya.",
                ]);
            }

            $staged[$path] = $contents;
        }

        $deployment = $this->deployments->addBinaryFiles(
            project: $project,
            actor: $request->user(),
            expectedVersion: $validated['base_version'] ?? null,
            contents: $staged,
        );

        return redirect()
            ->route('projects.show', $project)
            ->with('success', count($staged).' aset disimpan sebagai revisi kerja baru ('.count($deployment->files).' file total).');
    }

    /**
     * Reject path-hostile names instead of silently rewriting them.
     */
    private function assetName(string $original): string
    {
        $name = basename(str_replace('\\', '/', $original));
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..'
            || mb_strlen($name, 'UTF-8') > 255
            || preg_match('/[<>:"|?*\x00-\x1F\x7F]|[. ]$/u', $name) === 1) {
            throw ValidationException::withMessages([
                'assets' => "Nama file {$original} tidak dapat dipakai.",
            ]);
        }

        return $name;
    }

    public function update(
        UpdateDeploymentFileRequest $request,
        Project $project,
        DeploymentFile $file,
    ): RedirectResponse {
        Gate::authorize('update', $project);
        $working = $project->workingDeployment;
        abort_unless($working instanceof Deployment, 404);

        $deployment = $this->deployments->deployEdit(
            project: $project,
            base: $working,
            actor: $request->user(),
            file: $file,
            content: $request->validated('content'),
            expectedVersion: $request->expectedVersion(),
        );

        return $this->redirectToFile($project, $deployment, $file->path);
    }

    /**
     * Save several edited files as one revision.
     */
    public function batchUpdate(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:0'],
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*.path' => ['required', 'string', 'max:512'],
            'files.*.content' => ['present', 'nullable', 'string', 'max:'.SiteDeploymentService::MAX_EDIT_BYTES],
        ]);

        $contents = [];
        foreach ($validated['files'] as $entry) {
            $contents[$entry['path']] = $entry['content'] ?? '';
        }

        if ($contents === []) {
            throw ValidationException::withMessages(['files' => 'Tidak ada perubahan yang dikirim.']);
        }

        $deployment = $this->deployments->editFiles(
            project: $project,
            actor: $request->user(),
            expectedVersion: $validated['base_version'] ?? null,
            contents: $contents,
        );

        return redirect()
            ->route('projects.show', $project)
            ->with('success', count($contents).' file disimpan sebagai satu revisi kerja.');
    }

    private function redirectToFile(Project $project, Deployment $deployment, string $path): RedirectResponse
    {
        $newFile = $deployment->files->firstWhere('path', $path);

        return redirect()
            ->route('projects.show', ['project' => $project, 'file' => $newFile?->id])
            ->with('success', 'Perubahan disimpan sebagai revisi kerja baru.');
    }
}
