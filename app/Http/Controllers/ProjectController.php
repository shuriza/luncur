<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\DeploymentFile;
use App\Models\DeploymentWebhookDelivery;
use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\ProjectMember;
use App\Models\Release;
use App\Models\ReleaseApproval;
use App\Models\ScheduledPublication;
use App\Services\AccountPlanService;
use App\Services\ContentStore;
use App\Services\DeploymentCommitter;
use App\Services\DeploymentWebhookService;
use App\Services\ProjectService;
use App\Services\ProjectTrafficService;
use App\Services\ReleaseApprovalService;
use App\Services\SiteDeploymentService;
use App\Services\SiteReadinessService;
use App\Support\ActivityActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectController extends Controller
{
    public function __construct(
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
        private SiteReadinessService $readiness,
        private ProjectTrafficService $traffic,
        private DeploymentWebhookService $webhooks,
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
            // The project never became visible, so its creation must not stay in
            // the activity feed: the row would survive the purge as a
            // project-less event and report a website the user never got.
            ActivityEvent::query()->where('project_id', $project->id)->delete();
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
            $key = app(ContentStore::class)->fileKey(
                app(DeploymentCommitter::class)->prefix($project, $working),
                $selectedFile->path,
            );
            $content = app(ContentStore::class)->read($key);
        }

        $analyticsDays = in_array((int) $request->query('analytics_days'), [7, 30, 90], true)
            ? (int) $request->query('analytics_days')
            : ProjectTrafficService::WINDOW_DAYS;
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
                // The address to hand a visitor. When a verified custom host
                // exists it is the preferred one; otherwise it is the slug URL.
                // Without this the dashboard only ever advertised the slug even
                // for a project that answers on its own domain.
                'customPublicUrl' => $project->customPublicUrl(),
                'previewUrl' => route('projects.preview', $project),
                'workingDeploymentId' => $project->working_deployment_id,
                'publishedRelease' => $this->releaseSummary($project->publishedRelease),
                'configuration' => $project->servingConfiguration(),
                'requiresReleaseApproval' => (bool) $project->requires_release_approval,
                'canReviewReleases' => app(ReleaseApprovalService::class)->canReview($project, $request->user()),
                'pendingApprovals' => $this->pendingApprovals($project),
                'pendingSchedules' => $this->pendingSchedules($project),
                'canManageMembers' => Gate::allows('manageMembers', $project),
                'canUpdate' => Gate::allows('update', $project),
                'canPublish' => Gate::allows('publish', $project),
                'isOwner' => $project->user_id === $request->user()->id,
                'canManageSettings' => Gate::allows('manageSettings', $project),
                'hasSitePassword' => $project->hasSitePassword(),
                /*
                 * Only a manager sees the callback URL. It commonly embeds a
                 * provider secret (`hooks.slack.com/services/...`), and a
                 * `viewer` can read the project page but cannot manage its
                 * settings — so sending it to every member would leak an
                 * integration credential to the lowest-privilege role. The
                 * secret itself is never sent, only whether one exists.
                 */
                'webhookUrl' => Gate::allows('manageSettings', $project) ? $project->webhook_url : null,
                'hasWebhookSecret' => Gate::allows('manageSettings', $project) && $project->webhook_secret !== null,
                /*
                 * Delivery history is part of the same integration as the
                 * callback URL — it names the endpoint and the status the
                 * consumer answered — so it is gated by the same ability
                 * instead of being readable by every member who can open the
                 * project.
                 */
                'webhookDeliveries' => $this->webhookDeliveries($project),
            ],
            'team' => [
                'members' => $project->members()->with('user:id,name,email')->orderBy('created_at')->get()->map(fn (ProjectMember $member): array => [
                    'id' => $member->id,
                    'userId' => $member->user_id,
                    'name' => $member->user->name,
                    'email' => $member->user->email,
                    'role' => $member->role,
                ])->values(),
                'invitations' => Gate::allows('manageMembers', $project)
                    ? $project->invitations()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->get()->map(fn (ProjectInvitation $invitation): array => [
                        'id' => $invitation->id,
                        'email' => $invitation->email,
                        'role' => $invitation->role,
                        'expiresAt' => $invitation->expires_at->toIso8601String(),
                    ])->values()
                    : [],
                'ownerId' => $project->user_id,
                'currentUserId' => $request->user()->id,
                'plan' => app(AccountPlanService::class)->definition($project->user),
            ],
            'analytics' => $project->user_id === $request->user()->id
                ? $this->traffic->summary($project, $analyticsDays)
                : $this->emptyAnalytics($analyticsDays),
            'analyticsDays' => $analyticsDays,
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

                'heartbeatAt' => $deployment->heartbeat_at?->toIso8601String(),
                'ageSeconds' => max(0, (int) $deployment->created_at?->diffInSeconds(now())),
                'publishedAt' => ($deployment->published_at ?? $deployment->created_at)?->toIso8601String(),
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
                    'label' => ActivityActions::label($event->action),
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
                    // Verified is not the same as serving: a suspended or
                    // trashed project keeps its DNS proof but stops serving, so
                    // the UI can tell "verified" from "verified and live".
                    'serving' => $domain->isServed() && $project->isPubliclyServable(),
                    'verificationRecord' => Gate::allows('manageSettings', $project)
                        ? $domain->safeVerificationRecord()
                        : ['type' => 'TXT', 'name' => '_luncur-verification.'.$domain->host, 'value' => null],
                    'originUrl' => $domain->originUrl(),
                    'cnameTarget' => config('luncur.custom_domain_target') ?: null,
                    'verifiedAt' => $domain->verified_at?->toIso8601String(),
                    'lastError' => $domain->last_error,
                ]),
            'readiness' => $working === null ? null : $this->readiness->report($working),
        ]);
    }

    public function downloadAnalytics(Request $request, Project $project): StreamedResponse
    {
        Gate::authorize('view', $project);
        abort_unless($project->user_id === $request->user()->id, 403);
        $days = $request->integer('days', ProjectTrafficService::WINDOW_DAYS);
        abort_unless(in_array($days, [7, 30, 90], true), 422);
        $filename = $project->slug.'-analytics-'.$days.'d.csv';

        // The rows are streamed from the database straight into the CSV, so the
        // response never holds the whole period in memory.
        return response()->streamDownload(function () use ($project, $days): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Tanggal UTC', 'Path', 'Tampilan'], ',', '"', '\\');
            foreach ($this->traffic->streamRows($project, $days) as $row) {
                fputcsv($output, [$row['day'], $row['path'], $row['views']], ',', '"', '\\');
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('manageSettings', $project);
        $validated = $request->validated();

        // Only what the form actually changed is sent, so re-submitting an
        // untouched field never consumes a version bump.
        $slug = $validated['slug'] ?? null;
        $name = $validated['name'] ?? null;
        $slug = is_string($slug) && $slug !== $project->slug ? $slug : null;
        $name = is_string($name) && $name !== $project->name ? $name : null;
        $requiresApproval = $validated['requires_release_approval'] ?? null;
        $expectedVersion = $request->expectedVersion();

        if ($requiresApproval !== null && (bool) $requiresApproval !== (bool) $project->requires_release_approval) {
            // Turning the gate off publishes nothing by itself, and turning it
            // on does not invalidate work already reviewed: pending requests
            // keep their meaning, they just stop being required. The service
            // still advances the project version so a stale publish cannot
            // silently race this decision.
            $project = $this->projects->updateReleaseApproval(
                project: $project,
                actor: $request->user(),
                requiresApproval: (bool) $requiresApproval,
                expectedVersion: $expectedVersion,
            );
            $expectedVersion = $project->lock_version;
        }

        if ($slug !== null || $name !== null) {
            $project = $this->projects->updateIdentity(
                $project,
                $slug,
                $name,
                $expectedVersion,
            );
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

        // Deletion is two-stage: trash first, then purge. The route binds with
        // trashed records so the trash page can empty itself, which also makes
        // a live project bindable — reaching here with one is a mistake, not a
        // request to destroy it outright.
        if (! $project->trashed()) {
            return back()->with('error', 'Pindahkan proyek ke sampah sebelum menghapusnya permanen.');
        }

        $this->deployments->deleteProjectFiles($project);
        $this->projects->purge($project);

        return redirect()->route('dashboard')->with('success', 'Proyek dihapus permanen.');
    }

    public function duplicate(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('update', $project);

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

    /**
     * Integration diagnostics are visible only to settings managers.
     *
     * @return list<array{id: string, event: string, status: string, attempts: int, responseStatus: int|null, lastError: string|null, deploymentId: string, deploymentStatus: string|null, createdAt: string|null, lastAttemptAt: string|null, deliveredAt: string|null}>
     */
    private function webhookDeliveries(Project $project): array
    {
        if (! Gate::allows('manageSettings', $project)) {
            return [];
        }

        return array_map(fn (DeploymentWebhookDelivery $delivery): array => [
            'id' => $delivery->id,
            'event' => $delivery->event,
            'status' => $delivery->status,
            'attempts' => $delivery->attempts,
            'responseStatus' => $delivery->response_status,
            'lastError' => $delivery->last_error,
            'deploymentId' => $delivery->deployment_id,
            'deploymentStatus' => $delivery->deployment?->status,
            'createdAt' => $delivery->created_at?->toIso8601String(),
            'lastAttemptAt' => $delivery->last_attempt_at?->toIso8601String(),
            'deliveredAt' => $delivery->delivered_at?->toIso8601String(),
        ], $this->webhooks->recentFor($project));
    }

    /**
     * Requests waiting on a decision.
     *
     * @return list<array{id: string, deploymentId: string, requestedBy: string|null, note: string|null, createdAt: string}>
     */
    private function pendingApprovals(Project $project): array
    {
        return array_values(ReleaseApproval::query()
            ->where('project_id', $project->id)
            ->where('status', ReleaseApproval::STATUS_PENDING)
            ->with('requester:id,name,email')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (ReleaseApproval $approval): array => [
                'id' => $approval->id,
                'deploymentId' => $approval->deployment_id,
                // An approval outlives the account that requested it: the
                // relation is nulled rather than deleted.
                'requestedBy' => $approval->requester?->email,
                'note' => $approval->note,
                'createdAt' => $approval->created_at->toIso8601String(),
            ])
            ->all());
    }

    /**
     * Publications this project is still waiting on.
     *
     * `lastError` is surfaced deliberately: a schedule that was due but could
     * not publish is otherwise invisible, and the owner would believe the
     * launch happened when it did not.
     *
     * @return list<array{id: string, deploymentId: string, publishAt: string, note: string|null, lastError: string|null}>
     */
    private function pendingSchedules(Project $project): array
    {
        return array_values($project->scheduledPublications()
            ->where('status', ScheduledPublication::STATUS_PENDING)
            ->orderBy('publish_at')
            ->limit(20)
            ->get()
            ->map(fn (ScheduledPublication $schedule): array => [
                'id' => $schedule->id,
                'deploymentId' => $schedule->deployment_id,
                'publishAt' => $schedule->publish_at->toIso8601String(),
                'note' => $schedule->note,
                'lastError' => $schedule->last_error,
            ])
            ->all());
    }

    /** @return array{days: int, totalViews: int, daily: list<array{date: string, views: int}>, topPages: list<array{path: string, views: int}>} */
    private function emptyAnalytics(int $days): array
    {
        $today = now('UTC')->startOfDay();
        $daily = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $daily[] = [
                'date' => $today->copy()->subDays($days - 1 - $offset)->toDateString(),
                'views' => 0,
            ];
        }

        return ['days' => $days, 'totalViews' => 0, 'daily' => $daily, 'topPages' => []];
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
