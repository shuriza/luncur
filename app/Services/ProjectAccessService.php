<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\ApiToken;
use App\Models\CustomDomain;
use App\Models\PreviewShare;
use App\Models\Project;
use App\Models\User;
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
     * `$countAsVisit` exists because one page view is several requests: the
     * document plus its assets. Counting each of them would report a single
     * visit as half a dozen, which is worse than reporting nothing.
     *
     * @return array{share: PreviewShare, project: Project}|null
     */
    public function resolveShare(string $token, bool $countAsVisit = false): ?array
    {
        $share = PreviewShare::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if (! $share instanceof PreviewShare || ! $share->isUsable()) {
            return null;
        }

        $project = Project::withTrashed()->find($share->project_id);
        if (! $project instanceof Project || $project->trashed()) {
            return null;
        }

        if ($countAsVisit) {
            $share->forceFill([
                'access_count' => $share->access_count + 1,
                'last_accessed_at' => now(),
            ])->save();
        }

        return ['share' => $share, 'project' => $project];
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
        $domain = CustomDomain::query()->where('host', $normalized)->first();

        if (! $domain instanceof CustomDomain) {
            return null;
        }

        $project = Project::find($domain->project_id);

        // An unverified host must not serve anything: otherwise claiming any
        // hostname would be enough to publish there, and the DNS proof the
        // whole flow exists to obtain would be decorative. A verified domain is
        // served; `active` additionally means a certificate has been issued.
        if (! $domain->isServed()) {
            return null;
        }

        return $project instanceof Project && $project->isPubliclyServable() ? $project : null;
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

        if (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $normalized) !== 1) {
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
