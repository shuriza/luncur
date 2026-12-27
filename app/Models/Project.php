<?php

namespace App\Models;

use App\Services\ProjectAccessService;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property string $slug
 * @property string|null $working_deployment_id
 * @property string|null $published_release_id
 * @property int $lock_version
 * @property array{routing: string, not_found: string|null, redirects?: list<array{from: string, to: string, status: int}>}|null $configuration
 * @property Carbon|null $suspended_at
 * @property string|null $suspension_reason
 * @property string|null $webhook_url
 * @property string|null $webhook_secret
 * @property string|null $site_password
 * @property Carbon|null $deleted_at
 */
#[Fillable(['name', 'slug', 'working_deployment_id', 'published_release_id', 'configuration'])]
#[Hidden(['site_password'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, HasUlids, SoftDeletes;

    /** @return array{configuration: 'array', suspended_at: 'datetime'} */
    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'suspended_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Deployment, $this> */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /** @return HasMany<Release, $this> */
    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }

    /** @return HasMany<ScheduledPublication, $this> */
    public function scheduledPublications(): HasMany
    {
        return $this->hasMany(ScheduledPublication::class);
    }

    /** @return HasMany<DeploymentWebhookDelivery, $this> */
    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(DeploymentWebhookDelivery::class);
    }

    /** @return HasMany<ProjectSlug, $this> */
    public function slugs(): HasMany
    {
        return $this->hasMany(ProjectSlug::class);
    }

    /** @return HasMany<PreviewShare, $this> */
    public function previewShares(): HasMany
    {
        return $this->hasMany(PreviewShare::class);
    }

    /** @return HasMany<CustomDomain, $this> */
    public function customDomains(): HasMany
    {
        return $this->hasMany(CustomDomain::class);
    }

    /** @return HasMany<ProjectMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    /** @return HasMany<ProjectInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(ProjectInvitation::class);
    }

    /** @return BelongsTo<Deployment, $this> */
    public function workingDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'working_deployment_id');
    }

    /** @return BelongsTo<Release, $this> */
    public function publishedRelease(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'published_release_id');
    }

    public function isPublished(): bool
    {
        return $this->published_release_id !== null && ! $this->isSuspended();
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function isPubliclyServable(): bool
    {
        return $this->isPublished() && ! $this->trashed();
    }

    public function hasSitePassword(): bool
    {
        return $this->site_password !== null && $this->site_password !== '';
    }

    /** @return array{routing: string, not_found: string|null, redirects: list<array{from: string, to: string, status: int}>} */
    public function servingConfiguration(): array
    {
        /*
         * Once a project has been published, the release holds the
         * configuration that is actually served; the column is only the
         * pre-publication default. Reading the column after a publish reports a
         * configuration nothing is using, which is how a settings form ends up
         * showing "static" for a site that serves as a SPA.
         */
        $release = $this->publishedRelease;

        if ($release instanceof Release) {
            return [
                'routing' => $release->routing(),
                'not_found' => $release->notFoundDocument(),
                'redirects' => $release->configuration['redirects'] ?? [],
            ];
        }

        $configuration = $this->configuration ?? [];
        /** @var mixed $routing */
        $routing = $configuration['routing'] ?? 'static';
        /** @var mixed $notFound */
        $notFound = $configuration['not_found'] ?? null;

        return [
            'routing' => $routing === 'spa' ? 'spa' : 'static',
            'not_found' => is_string($notFound) && $notFound !== '' ? $notFound : null,
            'redirects' => $configuration['redirects'] ?? [],
        ];
    }

    /**
     * The address a visitor should use.
     *
     * When a separate content origin is configured, this points there: that is
     * the whole reason to configure one — the application origin should not be
     * the address printed on a business card.
     */
    public function publicUrl(): string
    {
        $origin = (string) config('luncur.content_origin', '');
        $base = $origin !== '' ? $origin : url('/');

        return rtrim($base, '/').'/s/'.$this->slug.'/';
    }

    /** Preferred verified custom hostname, if one has been attached. */
    public function customPublicUrl(): ?string
    {
        $domain = app(ProjectAccessService::class)->verifiedDomainForProject($this);

        return $domain instanceof CustomDomain ? $domain->originUrl() : null;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }
}
