<?php

namespace App\Providers;

use App\Contracts\StorageCapacity;
use App\Models\User;
use App\Services\ContentDisk;
use App\Services\LocalStorageCapacity;
use App\Services\ObjectStorageCapacity;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The content store answers "how much room is left" differently on a
        // local disk than on object storage. Binding the contract keeps that
        // swap a one-line change instead of a hunt through its callers.
        $this->app->bind(StorageCapacity::class, function (): StorageCapacity {
            return ContentDisk::isLocal()
                ? new LocalStorageCapacity
                : new ObjectStorageCapacity;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();
        $this->configureAuthorization();
    }

    /**
     * Limits on the expensive, abusable endpoints.
     *
     * Uploads are the costly operation: an archive is unpacked and every file is
     * hashed, so an unlimited endpoint is a way to make the machine do unbounded
     * work. Limits are per account where there is one, and per address otherwise.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('deployments', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($request->user()?->id !== null ? 'user:'.$request->user()->id : 'ip:'.$request->ip()));

        RateLimiter::for('project-creation', fn (Request $request): Limit => Limit::perHour(30)
            ->by($request->user()?->id !== null ? 'user:'.$request->user()->id : 'ip:'.$request->ip()));

        RateLimiter::for('domain-verification', fn (Request $request): Limit => Limit::perMinute(5)
            ->by($request->user()?->id !== null ? 'user:'.$request->user()->id : 'ip:'.$request->ip()));

        // Every file mutation copies the working directory and hashes every
        // file, exactly like an upload does, so it carries the same ceiling.
        RateLimiter::for('file-mutations', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($request->user()?->id !== null ? 'user:'.$request->user()->id : 'ip:'.$request->ip()));
    }

    /**
     * Platform operators are an explicit allowlist of account emails.
     *
     * The comparison is case-insensitive: addresses are stored the way the user
     * typed them, so an allowlist entry in a different case must still match.
     */
    protected function configureAuthorization(): void
    {
        Gate::define('operate', fn (User $user): bool => in_array(
            mb_strtolower($user->email),
            array_map('mb_strtolower', config('luncur.operator_emails', [])),
            true,
        ));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {

        // Never derive absolute application URLs from an untrusted Host header.
        // APP_URL is the configured canonical origin; custom domains build their
        // own public URL explicitly.
        URL::forceRootUrl(rtrim((string) config('app.url'), '/'));
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
