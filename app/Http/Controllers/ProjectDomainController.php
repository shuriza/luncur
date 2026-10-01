<?php

namespace App\Http\Controllers;

use App\Models\CustomDomain;
use App\Models\Project;
use App\Services\DnsTxtResolver;
use App\Services\ProjectAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProjectDomainController extends Controller
{
    public function __construct(
        private ProjectAccessService $access,
        private DnsTxtResolver $dns,
    ) {}

    public function store(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);

        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253'],
        ]);

        $this->access->addDomain($project, $request->user(), $validated['host']);

        return back()->with('success', 'Domain ditambahkan. Publikasikan catatan TXT verifikasi untuk melanjutkan.');
    }

    /**
     * Prove ownership by reading the record from DNS.
     *
     * The records are fetched by the server, not submitted by the visitor: a
     * value the user types proves nothing, since they can read the token from
     * this very page.
     */
    public function verify(Request $request, Project $project, CustomDomain $domain): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);
        abort_unless($domain->project_id === $project->id, 404);

        $observed = $this->dns->txtRecords($domain->verificationRecord()['name']);

        if ($observed === null) {
            return back()->with('error', 'Server ini tidak dapat menjalankan pencarian DNS, jadi kepemilikan domain belum dapat dibuktikan. Jalankan verifikasi dari server dengan resolusi DNS yang berfungsi.');
        }

        $this->access->verifyDomain($project, $request->user(), $domain->id, $observed);

        return back()->with('success', 'Domain terverifikasi dan dapat melayani situs setelah rilis publik tersedia. Arahkan CNAME ke target hosting Anda dan aktifkan TLS di reverse proxy.');
    }

    public function destroy(Request $request, Project $project, CustomDomain $domain): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);
        abort_unless($domain->project_id === $project->id, 404);

        $this->access->removeDomain($project, $request->user(), $domain->id);

        return back()->with('success', 'Domain dilepas dari proyek ini.');
    }
}
