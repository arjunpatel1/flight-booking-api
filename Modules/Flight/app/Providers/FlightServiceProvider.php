<?php

namespace Modules\Flight\Providers;

use Illuminate\Support\ServiceProvider;

class FlightServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Flight';
    protected string $moduleNameLower = 'flight';

    /**
     * Boot the application events.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(module_path($this->moduleName, 'database/migrations'));
        $this->loadViewsFrom(module_path($this->moduleName, 'resources/views'), 'flight');

        \Illuminate\Support\Facades\Event::subscribe(\Modules\Flight\Listeners\FlightNotificationSubscriber::class);

        // New tenants start with an empty flight catalog (airports, airlines,
        // aircraft and cabin classes) unless flight.copy_starter_catalog is on.
        \Modules\Saas\Models\Tenant::created(
            fn (\Modules\Saas\Models\Tenant $tenant) => app(\Modules\Flight\Listeners\SeedTenantFlightCatalog::class)->handle($tenant)
        );

        // A B2B partner who changes their login email in My Account: the
        // agency's record of them follows, so the two don't drift apart
        // (B2B-017). Only when they were the same address — a contact email
        // the agency set on purpose is left alone.
        \Modules\User\Models\User::updated(function (\Modules\User\Models\User $user) {
            if (! $user->wasChanged('email')) {
                return;
            }
            \Modules\Flight\Models\FlightAgent::query()->withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->where('email', $user->getOriginal('email'))
                ->update(['email' => $user->email]);
        });

        $this->registerCustomerRateLimits();

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\Flight\Console\ExpireUnconfirmedPnrBookings::class,
                \Modules\Flight\Console\ExpireFlightHolds::class,
                \Modules\Flight\Console\RepairPaidHoldSeats::class,
                \Modules\Flight\Console\RecountRouteSeats::class,
                \Modules\Flight\Console\AuditWalletBalances::class,
                \Modules\Flight\Console\ReconcileFlightPayments::class,
            ]);
            $this->app->booted(function ($app) {
                $schedule = $app[\Illuminate\Console\Scheduling\Schedule::class];
                // Paid bookings whose PNR did not arrive in time are sold out (full refund).
                $schedule->command(\Modules\Flight\Console\ExpireUnconfirmedPnrBookings::class)
                    ->everyMinute()
                    ->withoutOverlapping();
                // Timed-out fare locks put their seats back on sale.
                $schedule->command(\Modules\Flight\Console\ExpireFlightHolds::class)
                    ->everyMinute()
                    ->withoutOverlapping();
                // Paid online but the site never heard (browser closed, webhook
                // lost): ask the agency's own gateway and finish those bookings.
                $schedule->command(\Modules\Flight\Console\ReconcileFlightPayments::class)
                    ->everyFiveMinutes()
                    ->withoutOverlapping();
            });
        }
    }

    /**
     * Flight customers used the staff 'login' limiter, which counts by an
     * `identifier` field they never send: every customer behind one IP (an
     * office, a mobile network) shared 3 attempts a minute across sign-up and
     * login. Each now has its own budget, counted per person where possible.
     * FlightCustomerAuthController still locks 5 wrong passwords per account.
     */
    private function registerCustomerRateLimits(): void
    {
        $tooMany = fn (string $message) => fn ($request, array $headers) => response()->json([
            'message' => $message,
            'errors' => ['code' => 'TOO_MANY_ATTEMPTS', 'retry_after' => (int) ($headers['Retry-After'] ?? 60)],
        ], 429, $headers);

        \Illuminate\Support\Facades\RateLimiter::for('flight-customer-login', fn (\Illuminate\Http\Request $request) => [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(10)
                ->by('flight-customer-login|' . \Illuminate\Support\Str::lower(trim((string) $request->input('login'))) . '|' . $request->ip())
                ->response($tooMany('Too many login attempts. Please wait a minute and try again.')),
            \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
                ->by('flight-customer-login-ip|' . $request->ip())
                ->response($tooMany('Too many login attempts from this network. Please wait a minute and try again.')),
        ]);

        \Illuminate\Support\Facades\RateLimiter::for('flight-customer-register', fn (\Illuminate\Http\Request $request) => [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(10)
                ->by('flight-customer-register|' . \Illuminate\Support\Str::lower(trim((string) $request->input('email'))) . '|' . $request->ip())
                ->response($tooMany('Too many sign-up attempts. Please wait a minute and try again.')),
            \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                ->by('flight-customer-register-ip|' . $request->ip())
                ->response($tooMany('Too many sign-ups from this network. Please wait a minute and try again.')),
        ]);
    }

    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton(\Modules\Flight\Services\Supplier\SupplierHealthService::class);
        $this->app->singleton(\Modules\Flight\Services\Supplier\SupplierMappingService::class);
        $this->app->singleton(\Modules\Flight\Services\Supplier\SupplierManager::class);
        $this->app->singleton(\Modules\Flight\Services\Commission\FlightCommissionEngine::class);
        $this->app->singleton(\Modules\Flight\Services\B2B\FlightB2BNetworkService::class);
        $this->app->singleton(\Modules\Flight\Services\Wallet\FlightWalletLedgerService::class);
        $this->app->singleton(\Modules\Flight\Services\Subscription\FlightSubscriptionQuotaService::class);
        $this->app->singleton(\Modules\Flight\Services\Search\FlightSearchEngine::class);
        $this->app->singleton(\Modules\Flight\Services\Notification\Templates\FlightNotificationTemplateManager::class);
        $this->app->singleton(\Modules\Flight\Services\Notification\FlightNotificationService::class);
        $this->app->singleton(\Modules\Flight\Services\Webhook\FlightWebhookService::class);

        $this->app->register(DeferredFlightServiceProvider::class);
    }
}
