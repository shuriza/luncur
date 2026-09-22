<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();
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
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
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
