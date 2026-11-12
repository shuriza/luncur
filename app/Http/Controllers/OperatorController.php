<?php

namespace App\Http\Controllers;

use App\Models\ActivityEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\EntitlementResolver;
use App\Services\HealthCheckService;
use App\Services\ProjectReleaseService;
use App\Services\ProjectService;
use App\Services\SiteDeploymentService;
use App\Services\StorageMaintenanceService;
use App\Support\ActivityActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operator surface for incidents.
 *
 * Operators act on platform state (suspend, resume, inspect storage) but do not
 * automatically gain read access to private site content. Every action here is
 * recorded as an activity event.
 */
class OperatorController extends Controller
{
    public function __construct(
        private ProjectReleaseService $releases,
        private StorageMaintenanceService $maintenance,
        private SiteDeploymentService $deployments,
        private ProjectService $projects,
        private EntitlementResolver $plans,
        private HealthCheckService $health,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeOperator($request);
        $auditAction = trim((string) $request->query('audit_action', ''));
        $auditProject = trim((string) $request->query('audit_project', ''));

        if ($auditAction !== '' && mb_strlen($auditAction) > 50) {
            $auditAction = '';
        }

        if ($auditProject !== '' && ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $auditProject)) {
            $auditProject = '';
        }
        // One readiness report, shared with `/readyz` and `luncur:doctor`, so
        // an operator reading this panel sees the same verdict as the load
        // balancer — not a second opinion computed from different rules.
        $readiness = $this->health->report();

        return Inertia::render('operator/index', [
            'projects' => Project::query()
                ->withTrashed()
                ->with('user:id,name,email')
                // Counted in the same query: calling `deployments()->count()`
                // inside the map below ran one COUNT per project, up to a
                // hundred extra round-trips on every panel load.
                ->withCount('deployments')
                ->latest('updated_at')
                ->limit(100)
                ->get()
                ->map(fn (Project $project): array => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'slug' => $project->slug,
                    'owner' => $project->user?->email,
                    'isSuspended' => $project->isSuspended(),
                    // A project in the trash is the only one eligible for the
                    // permanent purge, so the panel has to say which it is.
                    'isTrashed' => $project->trashed(),
                    'reason' => $project->suspension_reason,
                    'suspendedAt' => $project->suspended_at?->toIso8601String(),
                    'deployments' => $project->deployments_count,
                ]),
            'accounts' => User::query()
                ->withCount('projects')
                ->with('subscriptions')
                // `effectivePlanKey()` and `paymentStatus()` each read the
                // account's subscriptions. Without this the relation is loaded
                // twice per account — two round trips for every row, on a panel
                // that lists a hundred of them.
                ->latest('created_at')
                ->limit(100)
                ->get(['id', 'name', 'email', 'plan', 'entitlement_override', 'entitlement_override_reason', 'entitlement_override_at'])
                ->map(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    // The assigned plan and the effective plan are separate: an
                    // override or an active subscription can make them differ,
                    // and an operator must be able to see which is in force.
                    'plan' => $user->plan,
                    'effectivePlan' => $this->plans->effectivePlanKey($user),
                    'paymentStatus' => $this->plans->paymentStatus($user),
                    'override' => $user->entitlement_override,
                    'overrideReason' => $user->entitlement_override_reason,
                    'overrideAt' => $user->entitlement_override_at?->toIso8601String(),
                    'projects' => $user->projects_count,
                ]),
            'planOptions' => collect((array) config('luncur.plans', []))
                ->map(fn (array $plan, string $id): array => [
                    'id' => $id,
                    'label' => $plan['label'],
                    'projects' => $plan['projects'],
                    'storage_bytes' => $plan['storage_bytes'],
                    'collaboration' => (bool) ($plan['collaboration'] ?? false),
                ])->values(),
            'audit' => (function () use ($auditAction, $auditProject) {
                $query = ActivityEvent::query()
                    ->with(['actor:id,name,email', 'project:id,name,slug'])
                    ->when($auditAction !== '', fn ($builder) => $builder->where('action', $auditAction))
                    ->when($auditProject !== '', fn ($builder) => $builder->where('project_id', $auditProject))
                    ->latest('id');

                return $query->paginate(30, ['*'], 'audit_page')->withQueryString()
                    ->through(fn (ActivityEvent $event): array => [
                        'id' => $event->id,
                        'action' => $event->action,
                        'label' => ActivityActions::label($event->action),
                        'isPlatform' => ActivityActions::isPlatform($event->action),
                        'details' => $this->redactAuditDetails($event->details),
                        'actor' => $event->actor?->email,
                        'project' => $event->project?->name,
                        'createdAt' => $event->created_at?->toIso8601String(),
                    ]);
            })(),
            'auditFilters' => [
                'action' => $auditAction,
                'project' => $auditProject,
            ],
            // Options carry the label so the filter reads as actions, not as
            // identifiers, while the value stays the stable action key.
            'auditActions' => ActivityEvent::query()->distinct()->orderBy('action')->pluck('action')
                ->map(fn (string $action): array => [
                    'value' => $action,
                    'label' => ActivityActions::label($action),
                ])
                ->values(),
            // One readiness report, shared with `/readyz` and `luncur:doctor`,
            // so this panel cannot disagree with the load balancer. Only status
            // labels and safe details are exposed: the same report is what the
            // public probes strip down before answering infrastructure.
            'readiness' => [
                'status' => $readiness['status'],
                'ready' => $this->health->ready($readiness['checks']),
                'checks' => collect($readiness['checks'])->map(fn (array $check): array => [
                    'status' => $check['status'],
                    'severity' => $check['severity'],
                    'detail' => $check['detail'],
                ])->all(),
            ],
            'storage' => $this->maintenance->inspect(),
            'freeSpace' => $this->maintenance->freeSpace(),
            'queuedJobs' => DB::table('jobs')->count(),
            'failedJobs' => DB::table('failed_jobs')->count(),
            'counts' => [
                'projects' => Project::count(),
                'trashed' => Project::onlyTrashed()->count(),
                'suspended' => Project::whereNotNull('suspended_at')->count(),
                'deployments' => Deployment::count(),
                'processing' => Deployment::where('status', Deployment::STATUS_PROCESSING)->count(),
                'failed' => Deployment::where('status', Deployment::STATUS_FAILED)->count(),
                // Age of the oldest revision still being prepared. A number
                // that keeps climbing is a wedged worker; the reaper sweeps at
                // 30 minutes, so an operator wants to see it before that.
                'oldestProcessingSeconds' => $this->oldestProcessingSeconds(),
            ],
        ]);
    }

    public function suspend(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeOperator($request);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->releases->suspend($project, $request->user(), $validated['reason']);

        return back()->with('success', "Proyek {$project->name} ditangguhkan.");
    }

    public function resume(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeOperator($request);

        $this->releases->resume($project, $request->user());

        return back()->with('success', "Penangguhan {$project->name} dibuka.");
    }

    public function purgeProject(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeOperator($request);

        if (! $project->trashed()) {
            return back()->with('error', 'Pindahkan proyek ke sampah sebelum menghapusnya permanen.');
        }

        // Recorded before the row disappears: the project id is written while
        // it still exists, and the foreign key nulls it out with the project.
        // The identifying fields travel in the details so the entry stays
        // readable afterwards.
        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $request->user()?->id,
            'action' => 'operator_purged',
            'details' => ['slug' => $project->slug, 'name' => $project->name],
        ]);

        $this->deployments->deleteProjectFiles($project);
        $this->projects->purge($project);

        return back()->with('success', 'Proyek dihapus permanen.');
    }

    /**
     * How long the oldest `processing` revision has been running, in seconds.
     */
    private function oldestProcessingSeconds(): ?int
    {
        $oldest = Deployment::query()
            ->where('status', Deployment::STATUS_PROCESSING)
            ->orderBy('created_at')
            ->first(['created_at']);

        if (! $oldest instanceof Deployment) {
            return null;
        }

        return max(0, (int) $oldest->created_at?->diffInSeconds(now()));
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function redactAuditDetails(array $details): array
    {
        /** @var array<string, mixed> $redacted */
        $redacted = $this->redactAuditValue($details);

        return $redacted;
    }

    /**
     * Redact sensitive keys at every nesting level. Activity details are JSON
     * owned by several services, so a top-level-only filter is too easy to
     * bypass when a new event groups provider data under `payload`.
     */
    private function redactAuditValue(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && $this->isSensitiveAuditKey($key)) {
            return '[REDACTED]';
        }

        if (! is_array($value)) {
            return $value;
        }

        $redacted = [];
        foreach ($value as $childKey => $childValue) {
            $redacted[$childKey] = $this->redactAuditValue(
                $childValue,
                is_string($childKey) ? $childKey : null,
            );
        }

        return $redacted;
    }

    private function isSensitiveAuditKey(string $key): bool
    {
        $lower = mb_strtolower($key);

        return in_array($lower, [
            'token', 'token_hash', 'plaintext', 'password', 'secret', 'credential',
            'content', 'email', 'path', 'file_path', 'original_name',
        ], true)
            || str_contains($lower, 'token')
            || str_contains($lower, 'password')
            || str_contains($lower, 'secret')
            || str_contains($lower, 'credential');
    }

    /**
     * Operators are an allowlist of account emails, compared case-insensitively
     * by the `operate` gate: addresses are stored the way the user typed them,
     * so a differently-cased entry must still match.
     */
    private function authorizeOperator(Request $request): void
    {
        Gate::authorize('operate');
    }
}
