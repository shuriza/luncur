<?php

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\Project;
use App\Models\ProjectSlug;
use App\Models\User;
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
     * @param  array{routing?: string, not_found?: string|null}|null  $configuration
     *                                                                                null keeps the installation default
     */
    public function create(User $owner, string $name, ?string $slug, ?array $configuration = null): Project
    {
        return DB::transaction(function () use ($owner, $name, $slug, $configuration): Project {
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
        });
    }

    /**
     * Pick a free slug. The reservation row is written by the caller once the
     * project exists, because the reservation references the project.
     */
    public function availableSlug(string $value, ?Project $project = null): string
    {
        $base = Str::slug($value) ?: 'website';
        $base = Str::limit($base, 72, '');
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
        DB::transaction(function () use ($project): void {
            ProjectSlug::query()->where('project_id', $project->id)->delete();
            $project->forceDelete();
        });
    }

    public function rename(Project $project, string $slug, ?int $expectedVersion): Project
    {
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            throw ValidationException::withMessages([
                'slug' => 'Alamat ini dicadangkan untuk sistem. Pilih alamat lain.',
            ]);
        }

        $reservation = ProjectSlug::query()->whereKey($slug)->first();
        if ($reservation !== null && $reservation->project_id !== $project->id) {
            throw ValidationException::withMessages(['slug' => 'Alamat ini sudah dipakai proyek lain.']);
        }

        return DB::transaction(function () use ($project, $slug, $expectedVersion): Project {
            $current = Project::whereKey($project->id)->lockForUpdate()->first();
            if (! $current instanceof Project) {
                abort(404);
            }

            if ($expectedVersion !== null && $current->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'base_version' => 'Proyek berubah sejak halaman ini dibuka. Muat ulang halaman sebelum mencoba lagi.',
                ]);
            }

            ProjectSlug::query()->updateOrCreate(['slug' => $slug], ['project_id' => $project->id]);

            $updated = Project::whereKey($project->id)
                ->where('lock_version', $current->lock_version)
                ->update(['slug' => $slug, 'lock_version' => $current->lock_version + 1]);

            if ($updated !== 1) {
                throw ValidationException::withMessages([
                    'base_version' => 'Proyek berubah sejak halaman ini dibuka. Muat ulang halaman sebelum mencoba lagi.',
                ]);
            }

            ActivityEvent::create([
                'project_id' => $project->id,
                'actor_id' => $project->user_id,
                'action' => 'slug_changed',
                'details' => ['from' => $current->slug, 'to' => $slug],
            ]);

            return $project->refresh();
        });
    }

    public function duplicate(Project $project, User $actor, string $name): Project
    {
        $copy = $this->create($actor, $name, $name);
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

    private function slugAvailable(string $slug, ?Project $project): bool
    {
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            return false;
        }

        $reservation = ProjectSlug::query()->whereKey($slug)->first();
        if ($reservation !== null) {
            return $project !== null && $reservation->project_id === $project->id;
        }

        return ! Project::withTrashed()->where('slug', $slug)->exists();
    }
}
