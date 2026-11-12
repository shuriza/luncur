<?php

namespace App\Services;

use App\Exceptions\StaleProjectException;
use App\Models\ActivityEvent;
use App\Models\Project;
use App\Models\ProjectSlug;
use App\Models\User;
use App\Notifications\AccountNotifier;
use App\Support\ActivityActions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Project identity and lifecycle: slugs, creation, duplication, and trash.
 *
 * A project's identity is its ULID. The public slug is an address that can be
 * changed, so previous addresses are reserved instead of becoming free for
 * another account to claim.
 */
class ProjectService
{
    /**
     * Slugs that must not be handed to user projects because they collide with
     * reserved platform paths.
     *
     * @var list<string>
     */
    public const RESERVED_SLUGS = [
        'admin', 'api', 'app', 'assets', 'build', 'dashboard', 'fonts', 'health',
        'images', 'login', 'logout', 'p', 'password', 'register', 's', 'settings',
        'storage', 'up', 'user', 'vendor',
    ];

    /**
     * A null configuration keeps the installation default.
     *
     * @param  array{routing?: string, not_found?: string|null, redirects?: list<array{from: string, to: string, status: int}>}|null  $configuration
     */
    public function create(User $owner, string $name, ?string $slug, ?array $configuration = null): Project
    {
        return $this->guardSlugConflict(fn (): Project => DB::transaction(function () use ($owner, $name, $slug, $configuration): Project {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            app(AccountPlanService::class)->assertCanCreateProject($owner);
            $resolved = $this->availableSlug($slug ?? $name);

            $project = $owner->projects()->create([
                'name' => $name,
                'slug' => $resolved,
                'configuration' => $configuration ?? config('luncur.default_configuration'),
                'lock_version' => 0,
            ]);

            ProjectSlug::query()->updateOrCreate(
                ['slug' => $resolved],
                ['project_id' => $project->id],
            );

            ActivityEvent::create([
                'project_id' => $project->id,
                'actor_id' => $owner->id,
                'action' => 'project_created',
                'details' => ['slug' => $resolved],
            ]);

            return $project;
        }));
    }

    /**
     * Pick a free slug. The reservation row is written by the caller once the
     * project exists, because the reservation references the project.
     */
    public function availableSlug(string $value, ?Project $project = null): string
    {
        $base = $this->normalizeSlug($value) ?: 'website';
        $candidate = $base;
        $counter = 2;

        while (! $this->slugAvailable($candidate, $project)) {
            $candidate = $base.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Remove a project and every record that references it.
     */
    public function purge(Project $project): void
    {
        // Captured before the row disappears: the owner's storage marker may
        // need clearing once this project's bytes are gone.
        $owner = $project->user;

        DB::transaction(function () use ($project): void {
            ProjectSlug::query()->where('project_id', $project->id)->delete();
            $project->forceDelete();
        });

        if ($owner instanceof User) {
            app(AccountNotifier::class)->refreshStorageWarning($owner);
        }
    }

    /**
     * Change the project's identity: its public address, its display name, or
     * both.
     *
     * A null argument leaves that attribute alone. Everything is applied under
     * one row lock and one version check, so a form rendered before another
     * tab's change is rejected instead of overwriting it, and a successful
     * change advances `lock_version` so the next stale form is rejected too.
     */
    public function updateIdentity(Project $project, ?string $slug, ?string $name, ?int $expectedVersion): Project
    {
        if ($slug !== null) {
            $slug = $this->normalizeSlug($slug);

            if ($slug === '') {
                throw ValidationException::withMessages([
                    'slug' => 'Alamat publik harus memuat huruf atau angka.',
                ]);
            }

            $this->assertSlugIsFree($project, $slug);
        }

        return $this->guardSlugConflict(fn (): Project => DB::transaction(function () use ($project, $slug, $name, $expectedVersion): Project {
            $current = Project::whereKey($project->id)->lockForUpdate()->first();
            if (! $current instanceof Project) {
                abort(404);
            }

            if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
                throw StaleProjectException::forField('base_version');
            }

            // Normalising can turn a submitted value back into the address the
            // project already has; that is not a change worth a new version.
            if ($slug === $current->slug) {
                $slug = null;
            }

            if ($name === $current->name) {
                $name = null;
            }

            if ($slug === null && $name === null) {
                return $current;
            }

            /** @var array<string, mixed> $attributes */
            $attributes = ['lock_version' => $current->lock_version + 1];

            if ($name !== null) {
                $attributes['name'] = $name;
            }

            if ($slug !== null) {
                $attributes['slug'] = $slug;
                ProjectSlug::query()->updateOrCreate(['slug' => $slug], ['project_id' => $project->id]);
            }

            $updated = Project::whereKey($project->id)
                ->where('lock_version', $current->lock_version)
                ->update($attributes);

            if ($updated !== 1) {
                throw StaleProjectException::forField('base_version');
            }

            if ($slug !== null) {
                ActivityEvent::create([
                    'project_id' => $project->id,
                    'actor_id' => $project->user_id,
                    'action' => 'slug_changed',
                    'details' => ['from' => $current->slug, 'to' => $slug],
                ]);
            }

            if ($name !== null) {
                ActivityEvent::create([
                    'project_id' => $project->id,
                    'actor_id' => $project->user_id,
                    'action' => 'renamed',
                    'details' => ['from' => $current->name, 'to' => $name],
                ]);
            }

            return $project->refresh();
        }));
    }

    /**
     * Toggle the release review gate under the same optimistic-concurrency rule
     * as the project's identity and revision pointers.
     */
    public function updateReleaseApproval(
        Project $project,
        User $actor,
        bool $requiresApproval,
        ?int $expectedVersion,
    ): Project {
        return DB::transaction(function () use ($project, $actor, $requiresApproval, $expectedVersion): Project {
            $current = Project::query()->whereKey($project->id)->lockForUpdate()->first();
            if (! $current instanceof Project) {
                abort(404);
            }

            if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
                throw StaleProjectException::forField('base_version');
            }

            if ((bool) $current->requires_release_approval === $requiresApproval) {
                return $current;
            }

            $updated = Project::query()
                ->whereKey($current->id)
                ->where('lock_version', $current->lock_version)
                ->update([
                    'requires_release_approval' => $requiresApproval,
                    'lock_version' => $current->lock_version + 1,
                ]);

            if ($updated !== 1) {
                throw StaleProjectException::forField('base_version');
            }

            ActivityEvent::create([
                'project_id' => $current->id,
                'actor_id' => $actor->id,
                'action' => ActivityActions::RELEASE_APPROVAL_GATE_CHANGED,
                'details' => [
                    'from' => (bool) $current->requires_release_approval,
                    'to' => $requiresApproval,
                ],
            ]);

            return $current->refresh();
        });
    }

    public function duplicate(Project $project, User $actor, string $name): Project
    {
        /*
         * The copy starts from how the source is actually served: a duplicated
         * SPA that began on the installation default would silently lose its
         * deep links the moment it was published.
         */
        $copy = $this->create($actor, $name, $name, $project->servingConfiguration());
        // Read the pointer from the database: the caller's instance may predate
        // the revision that is currently the working copy.
        $source = $project->workingDeployment()->first();

        if ($source !== null) {
            app(SiteDeploymentService::class)->snapshotDeployment(
                project: $copy,
                actor: $actor,
                source: $source,
                paths: null,
                expectedVersion: $copy->lock_version,
                note: 'Salinan dari '.$project->name.'.',
                sourceLabel: 'duplicate',
                allowForeignSource: true,
            );
        }

        return $copy->refresh();
    }

    /**
     * Refuse an address the system reserved or another project already owns.
     *
     * A previous address of this same project stays usable by it: the
     * reservation row exists to keep it away from everyone else.
     */
    private function assertSlugIsFree(Project $project, string $slug): void
    {
        if ($this->isReservedSlug($slug)) {
            throw ValidationException::withMessages([
                'slug' => 'Alamat ini dicadangkan untuk sistem. Pilih alamat lain.',
            ]);
        }

        $reservation = ProjectSlug::query()->whereKey($slug)->first();
        if ($reservation !== null && $reservation->project_id !== $project->id) {
            throw ValidationException::withMessages(['slug' => 'Alamat ini sudah dipakai proyek lain.']);
        }
    }

    /**
     * The single rule that turns a requested address into the one we store.
     *
     * Creating and renaming must agree: storing the raw request on rename let a
     * project acquire an address (`my_site`) that creating the same project
     * could never produce (`my-site`).
     */
    private function normalizeSlug(string $value): string
    {
        return Str::limit(Str::slug($value), 72, '');
    }

    /**
     * Reserved names are reserved however they are spelled: `Dashboard` would
     * normalise onto the platform's own `dashboard` path.
     */
    private function isReservedSlug(string $slug): bool
    {
        return in_array(strtolower($slug), self::RESERVED_SLUGS, true);
    }

    /**
     * Report a write-time slug collision as a taken address, not a fault.
     *
     * The availability pre-check cannot be atomic with the write: the
     * reservation row it would have to lock does not exist yet. Two renames to
     * the same free address therefore both pass it, and the loser meets a
     * unique index. That is a conflict between two users, so it belongs on the
     * `slug` field like every other taken address — and the surrounding
     * transaction rolls the half-applied change back.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guardSlugConflict(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'Alamat ini sudah dipakai proyek lain.']);
        }
    }

    private function slugAvailable(string $slug, ?Project $project): bool
    {
        if ($this->isReservedSlug($slug)) {
            return false;
        }

        $reservation = ProjectSlug::query()->whereKey($slug)->first();
        if ($reservation !== null) {
            return $project !== null && $reservation->project_id === $project->id;
        }

        return ! Project::withTrashed()->where('slug', $slug)->exists();
    }
}
