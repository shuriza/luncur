<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Project;
use App\Services\ProjectAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * API credentials for automation.
 *
 * The plaintext value exists only in the response that creates it, because only
 * its hash is stored. It is handed over once, through the session flash, and
 * never again — a page that could show it later would mean storing it.
 */
class ApiTokenController extends Controller
{
    public function __construct(private ProjectAccessService $access) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/tokens', [
            'tokens' => $user->apiTokens()
                ->with('project:id,name,slug')
                ->latest('created_at')
                ->get()
                ->map(fn (ApiToken $token): array => [
                    'id' => $token->id,
                    'name' => $token->name,
                    'scopes' => $token->scopes,
                    'project' => $token->project === null ? null : [
                        'id' => $token->project->id,
                        'name' => $token->project->name,
                    ],
                    'status' => $this->status($token),
                    'expiresAt' => $token->expires_at?->toIso8601String(),
                    'lastUsedAt' => $token->last_used_at?->toIso8601String(),
                    'createdAt' => $token->created_at?->toIso8601String(),
                ]),
            'projects' => $user->projects()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Project $project): array => ['id' => $project->id, 'name' => $project->name]),
            'scopes' => ApiToken::SCOPES,
            // A freshly minted token is flashed once; a reload cannot recover it.
            'plaintext' => $request->session()->get('api_token_plaintext'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Project::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'scopes' => ['required', 'array', 'min:1', 'max:3'],
            'scopes.*' => ['string', 'in:'.implode(',', ApiToken::SCOPES)],
            'project_id' => ['nullable', 'string', 'ulid'],
            'ttl_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $project = null;
        if (isset($validated['project_id'])) {
            $project = $request->user()->projects()->find($validated['project_id']);
            abort_unless($project instanceof Project, 404);
        }

        $created = $this->access->createToken(
            user: $request->user(),
            project: $project,
            name: $validated['name'],
            scopes: $validated['scopes'],
            ttlDays: $validated['ttl_days'] ?? null,
        );

        return back()
            ->with('success', 'Token dibuat. Salin sekarang — nilainya tidak ditampilkan lagi.')
            ->with('api_token_plaintext', $created['plaintext']);
    }

    public function destroy(Request $request, string $token): RedirectResponse
    {
        Gate::authorize('create', Project::class);

        $this->access->revokeToken($request->user(), $token);

        return back()->with('success', 'Token dicabut.');
    }

    private function status(ApiToken $token): string
    {
        if ($token->revoked_at !== null) {
            return 'revoked';
        }

        return $token->expires_at !== null && $token->expires_at->isPast()
            ? 'expired'
            : 'active';
    }
}
