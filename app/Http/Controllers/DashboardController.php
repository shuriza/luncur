<?php

namespace App\Http\Controllers;

use App\Models\Deployment;
use App\Models\Project;
use App\Services\AccountPlanService;
use App\Services\EntitlementResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /** @var list<string> */
    private const SORTS = ['updated', 'created', 'name', 'deployments'];

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $query = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'all');
        $sort = (string) $request->query('sort', 'updated');
        $perPage = (int) $request->query('per_page', 12);

        if (! in_array($status, ['all', 'published', 'draft', 'suspended'], true)) {
            $status = 'all';
        }

        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'updated';
        }

        $perPage = in_array($perPage, [12, 24, 48], true) ? $perPage : 12;

        $visibleProjects = Project::query()->where(function ($query) use ($user): void {
            $query->where('user_id', $user->id)
                ->orWhereHas('members', fn ($members) => $members->where('user_id', $user->id));
        });

        $builder = (clone $visibleProjects)
            ->with('workingDeployment')
            ->with('publishedRelease.deployment')
            ->withCount('deployments')
            ->when($query !== '', fn ($inner) => $inner->where(function ($search) use ($query): void {
                $search->where('name', 'like', "%{$query}%")
                    ->orWhere('slug', 'like', "%{$query}%");
            }))
            ->when($status === 'published', fn ($inner) => $inner->whereNotNull('published_release_id')->whereNull('suspended_at'))
            ->when($status === 'draft', fn ($inner) => $inner->whereNull('published_release_id')->whereNull('suspended_at'))
            ->when($status === 'suspended', fn ($inner) => $inner->whereNotNull('suspended_at'));

        match ($sort) {
            'created' => $builder->latest('created_at'),
            'name' => $builder->orderBy('name'),
            'deployments' => $builder->orderByDesc('deployments_count'),
            default => $builder->latest('updated_at'),
        };

        $projects = $builder->paginate($perPage)->withQueryString();

        return Inertia::render('dashboard', [
            'projects' => $projects->through(function (Project $project): array {
                $working = $project->workingDeployment;

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'slug' => $project->slug,
                    'lockVersion' => $project->lock_version,
                    'isPublished' => $project->isPublished(),
                    'isSuspended' => $project->isSuspended(),
                    'publicUrl' => $project->publicUrl(),
                    'deploymentsCount' => $project->deployments_count,
                    'fileCount' => $working === null ? 0 : $working->file_count,
                    'totalSize' => $working === null ? 0 : $working->total_size,
                    'publishedAt' => $project->publishedRelease?->created_at?->toIso8601String(),
                    'updatedAt' => $project->updated_at?->toIso8601String(),
                ];
            }),
            'filters' => ['q' => $query, 'status' => $status, 'sort' => $sort, 'per_page' => $perPage],
            // The CI snippets must point at the deployment that will run them,
            // so the base URL is derived from the request rather than hardcoded.
            'apiBaseUrl' => url('/api'),
            'projectChoices' => (clone $visibleProjects)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Project $project): array => ['id' => $project->id, 'name' => $project->name]),

            'stats' => [
                'projects' => $user->projects()->count(),
                'published' => $user->projects()->whereNotNull('published_release_id')->whereNull('suspended_at')->count(),
                'draft' => $user->projects()->whereNull('published_release_id')->whereNull('suspended_at')->count(),
                'deployments' => $this->deploymentCount($user->id),
                'storageBytes' => $this->storageUsage($user->id),
                'storageLimit' => app(AccountPlanService::class)->storageLimit($user),
                // The key and the label must describe the same plan. The label
                // already follows the effective entitlement, so the key has to
                // as well, or an override/subscription would show a key that
                // disagrees with its own label.
                'plan' => app(EntitlementResolver::class)->effectivePlanKey($user),
                'planLabel' => app(AccountPlanService::class)->definition($user)['label'],
                'projectLimit' => app(AccountPlanService::class)->projectLimit($user),
                'trashed' => $user->projects()->onlyTrashed()->count(),
            ],
        ]);
    }

    private function storageUsage(int $userId): int
    {
        return (int) Deployment::query()
            ->join('projects', 'projects.id', '=', 'deployments.project_id')
            ->where('projects.user_id', $userId)
            ->sum('deployments.total_size');
    }

    /**
     * Count a user's revisions in one query.
     *
     * The previous form hydrated every project just to add up a count column.
     * Trashed projects are excluded here to match `$user->projects()`, which
     * carries the soft-delete scope; `storageUsage()` deliberately keeps them,
     * because trashed files still occupy space until purged.
     */
    private function deploymentCount(int $userId): int
    {
        return (int) Deployment::query()
            ->join('projects', 'projects.id', '=', 'deployments.project_id')
            ->where('projects.user_id', $userId)
            ->whereNull('projects.deleted_at')
            ->count();
    }
}
