<?php

namespace App\Providers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Middleware\TrustProxies;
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
     * Requests per minute, per user, for each throttled action.
     *
     * Each action counts separately. A bare `throttle:10,1` keys its counter
     * by user only, so every throttled route shares it: typing a prompt
     * (dozens of estimate calls) used up the 10 allowed submits.
     */
    public const RATE_LIMITS = [
        'estimate' => 60,
        'generate' => 10,
        'refresh' => 10,
        'credits' => 10,
        'admin-report' => 20,
    ];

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
        $this->configureRateLimits();

        // Admins are listed by email in ADMIN_EMAILS (case-insensitive).
        Gate::define('view-admin-report', fn (User $user): bool => in_array(
            strtolower($user->email),
            (array) config('pixelforge.admin_emails'),
            true,
        ));

        // `composer run dev` also runs the scheduler, so reconcile works locally.
        DevCommands::artisan('schedule:work', 'scheduler');
    }

    /**
     * TRUSTED_PROXIES: empty (the default) for a server where Nginx or Caddy
     * talks to PHP-FPM directly; "*" or a list of addresses behind a load
     * balancer or CDN.
     */
    protected function configureTrustedProxies(): void
    {
        $proxies = trim((string) config('app.trusted_proxies'));

        if ($proxies !== '') {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
    }

    protected function configureRateLimits(): void
    {
        foreach (self::RATE_LIMITS as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)->by(
                $name.'|'.($request->user()?->getAuthIdentifier() ?? $request->ip()),
            ));
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Generated URLs (redirects, Inertia, Wayfinder) follow APP_URL's scheme,
        // so an https site never links to http even if a proxy hides it.
        URL::forceHttps(str_starts_with((string) config('app.url'), 'https://'));

        $this->configureTrustedProxies();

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
