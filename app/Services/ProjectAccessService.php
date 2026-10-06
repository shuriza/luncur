<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\ApiToken;
use App\Models\CustomDomain;
use App\Models\PreviewShare;
use App\Models\Project;
use App\Models\User;
use App\Notifications\AccountNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Preview sharing, custom-domain records, and API credentials.
 *
 * These features create real records and enforce real access rules. DNS
 * verification and certificate issuance require external infrastructure; the
 * code records the required proof and never claims success on its own.
 */
class ProjectAccessService
{
    /**
     * Create a read-only share pinned to one immutable deployment.
     *
     * @return array{share: PreviewShare, token: string}
     */
    public function share(Project $project, User $actor, string $deploymentId, ?string $label, ?int $ttlDays): array
    {
        $deployment = $project->deployments()->find($deploymentId);
        if ($deployment === null) {
            throw ValidationException::withMessages(['deployment' => 'Deployment tidak ditemukan pada proyek ini.']);
        }

        $token = Str::random(48);

        $share = $project->previewShares()->create([
            'deployment_id' => $deployment->id,
            'created_by' => $actor->id,
            'token_hash' => hash('sha256', $token),
            'label' => $label,
            'expires_at' => $ttlDays !== null ? now()->addDays($ttlDays) : null,
        ]);

        $this->record($project, $actor, 'share_created', [
            'share_id' => $share->id,
            'deployment_id' => $deployment->id,
            'expires_at' => $share->expires_at?->toIso8601String(),
        ]);

        return ['share' => $share, 'token' => $token];
    }

    public function revokeShare(Project $project, User $actor, string $shareId): void
    {
        $share = $project->previewShares()->find($shareId);
        if ($share === null) {
            throw ValidationException::withMessages(['share' => 'Link berbagi tidak ditemukan.']);
        }

        $share->forceFill(['revoked_at' => now()])->save();

        $this->record($project, $actor, 'share_revoked', ['share_id' => $share->id]);
    }

    /**
     * Resolve a share token.
     *
     * @return array{share: PreviewShare, project: Project}|null
     */
    public function resolveShare(string $token): ?array
    {
        $share = PreviewShare::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if (! $share instanceof PreviewShare || ! $share->isUsable()) {
            return null;
        }

        // A share may pin an unpublished draft, so it does not require a
        // release. It does follow the project's own availability: suspending or
        // trashing a project withdrew its content from the public slug, and a
        // share link is a public URL too.
        $project = Project::withTrashed()->find($share->project_id);
        if (! $project instanceof Project || $project->trashed() || $project->isSuspended()) {
            return null;
        }

        return ['share' => $share, 'project' => $project];
    }

    /**
     * Record one visit to a share.
     *
     * Counting is a separate step because only the caller knows whether a
     * document was actually served: counting here charged a visit for a 404.
     * The increment is one UPDATE, so two views arriving together cannot both
     * read the same count and write the same value back.
     */
    public function countVisit(PreviewShare $share): void
    {
        PreviewShare::query()->whereKey($share->id)->update([
            'access_count' => DB::raw('access_count + 1'),
            'last_accessed_at' => now(),
        ]);
    }

    public function addDomain(Project $project, User $actor, string $host): CustomDomain
    {
        $normalized = $this->normalizeHost($host);

        if (CustomDomain::query()->where('host', $normalized)->exists()) {
            throw ValidationException::withMessages(['host' => 'Domain ini sudah terdaftar.']);
        }

        $domain = $project->customDomains()->create([
            'host' => $normalized,
            'verification_token' => Str::random(32),
        ]);
        $domain->forceFill(['status' => CustomDomain::STATUS_PENDING])->save();

        $this->record($project, $actor, 'domain_added', ['host' => $normalized]);

        return $domain;
    }

    /**
     * Mark a domain verified once the published DNS record matches.
     *
     * The caller supplies the observed TXT records; without a real DNS lookup
     * this refuses to verify rather than assuming success.
     *
     * @param  list<string>  $observedRecords
     */
    public function verifyDomain(Project $project, User $actor, string $domainId, array $observedRecords): CustomDomain
    {
        $domain = $project->customDomains()->find($domainId);
        if ($domain === null) {
            throw ValidationException::withMessages(['domain' => 'Domain tidak ditemukan.']);
        }

        abort_if($domain->isServed(), 409, 'Domain ini sudah diverifikasi.');

        $expected = 'luncur-verify='.$domain->verification_token;
        if (! in_array($expected, $observedRecords, true)) {
            $domain->forceFill(['last_error' => 'Catatan TXT verifikasi belum ditemukan.'])->save();

            throw ValidationException::withMessages([
                'domain' => 'Catatan TXT verifikasi belum ditemukan pada DNS domain ini.',
            ]);
        }

        $domain->forceFill([
            'status' => CustomDomain::STATUS_VERIFIED,
            'verified_at' => now(),
            'last_error' => null,
        ])->save();

        $this->record($project, $actor, 'domain_verified', ['host' => $domain->host]);

        app(AccountNotifier::class)->domainVerified($project, $domain->host);

        return $domain;
    }

    public function removeDomain(Project $project, User $actor, string $domainId): void
    {
        $domain = $project->customDomains()->find($domainId);
        if ($domain === null) {
            throw ValidationException::withMessages(['domain' => 'Domain tidak ditemukan.']);
        }

        $host = $domain->host;
        $domain->delete();

        $this->record($project, $actor, 'domain_removed', ['host' => $host]);
    }

    /**
     * Resolve a verified custom host to its project for public serving.
     */
    public function resolveHost(string $host): ?Project
    {
        $normalized = strtolower(rtrim($host, '.'));
        if (! $this->isCanonicalHostname($normalized)) {
            return null;
        }

        $domain = CustomDomain::query()->where('host', $normalized)->first();

        if (! $domain instanceof CustomDomain) {
            return null;
        }

        $project = Project::find($domain->project_id);

        // An unverified host must not serve anything: otherwise claiming any
        // hostname would be enough to publish there, and the DNS proof the
        // whole flow exists to obtain would be decorative. Only a domain whose
        // TXT record was observed is served.
        if (! $domain->isServed()) {
            return null;
        }

        return $project instanceof Project && $project->isPubliclyServable() ? $project : null;
    }

    public function verifiedDomainForProject(Project $project): ?CustomDomain
    {
        return $project->customDomains()
            ->where('status', CustomDomain::STATUS_VERIFIED)
            ->orderBy('verified_at')
            ->first();
    }

    private function isCanonicalHostname(string $host): bool
    {
        if ($host === '' || str_ends_with($host, '.') || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        foreach (explode('.', $host) as $label) {
            if ($label === '' || strlen($label) > 63
                || preg_match('/^(?!-)[a-z0-9-]+(?<!-)$/D', $label) !== 1) {
                return false;
            }
        }

        return str_contains($host, '.');
    }

    /**
     * @param  list<string>  $scopes
     * @return array{token: ApiToken, plaintext: string}
     */
    public function createToken(User $user, ?Project $project, string $name, array $scopes, ?int $ttlDays): array
    {
        $invalid = array_diff($scopes, ApiToken::SCOPES);
        if ($scopes === [] || $invalid !== []) {
            throw ValidationException::withMessages(['scopes' => 'Scope token tidak valid.']);
        }

        $plaintext = 'lnc_'.Str::random(48);

        $token = ApiToken::create([
            'user_id' => $user->id,
            'project_id' => $project?->id,
            'name' => $name,
            'token_hash' => hash('sha256', $plaintext),
            'scopes' => $scopes,
            'expires_at' => $ttlDays !== null ? now()->addDays($ttlDays) : null,
        ]);

        ActivityEvent::create([
            'project_id' => $project?->id,
            'actor_id' => $user->id,
            'action' => 'api_token_created',
            'details' => ['name' => $name, 'scopes' => $scopes],
        ]);

        return ['token' => $token, 'plaintext' => $plaintext];
    }

    public function revokeToken(User $user, string $tokenId): void
    {
        $token = $user->apiTokens()->find($tokenId);
        if ($token === null) {
            throw ValidationException::withMessages(['token' => 'Token tidak ditemukan.']);
        }

        $token->forceFill(['revoked_at' => now()])->save();
    }

    public function resolveToken(string $plaintext): ?ApiToken
    {
        $token = ApiToken::query()->where('token_hash', hash('sha256', $plaintext))->first();

        if (! $token instanceof ApiToken || ! $token->isUsable()) {
            return null;
        }

        return $token;
    }

    public function touchToken(ApiToken $token): void
    {
        $token->forceFill(['last_used_at' => now()])->save();
    }

    private function normalizeHost(string $host): string
    {
        $normalized = strtolower(trim($host));
        $normalized = preg_replace('#^https?://#', '', $normalized) ?? $normalized;
        $normalized = rtrim(explode('/', $normalized)[0], '.');

        if (! $this->isCanonicalHostname($normalized)) {
            throw ValidationException::withMessages(['host' => 'Format domain tidak valid.']);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(Project $project, User $actor, string $action, array $details): void
    {
        ActivityEvent::create([
            'project_id' => $project->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'details' => $details,
        ]);
    }
}
