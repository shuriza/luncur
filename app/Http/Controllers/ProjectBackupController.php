<?php

namespace App\Http\Controllers;

use App\Models\Deployment;
use App\Models\Project;
use App\Services\ProjectBackupService;
use App\Services\SiteDeploymentService;
use App\Services\StorageQuotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Portable backup: download a snapshot with its manifest, or import one as a
 * new draft. Imported archives are treated as untrusted input and never carry
 * credentials or ownership.
 */
class ProjectBackupController extends Controller
{
    public function __construct(
        private ProjectBackupService $backups,
        private StorageQuotaService $quota,
    ) {}

    public function download(Project $project, Deployment $deployment): BinaryFileResponse
    {
        Gate::authorize('view', $project);

        $archive = $this->backups->export($project, $deployment);

        return response()->download(
            $archive,
            $project->slug.'-'.$deployment->id.'-backup.zip',
            [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        )->setPrivate()->deleteFileAfterSend(true);
    }

    public function import(Request $request): RedirectResponse
    {
        Gate::authorize('create', Project::class);

        $validated = $request->validate([
            'backup' => [
                'required',
                'file',
                'mimetypes:application/zip,application/x-zip-compressed,application/octet-stream',
                'max:'.(int) (SiteDeploymentService::MAX_UPLOAD_BYTES / 1024),
            ],
        ]);

        $this->quota->assertCapacity($request->user(), (int) $validated['backup']->getSize() * 2);

        $project = $this->backups->import($request->user(), $validated['backup']);

        return redirect()
            ->route('projects.show', $project)
            ->with('success', 'Cadangan diimpor sebagai draft baru. Periksa sebelum dipublikasikan.');
    }
}
