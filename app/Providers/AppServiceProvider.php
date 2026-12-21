<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

use App\Sdks\Partner\IgniteClient;
use App\Services\PaymentGateway\AxisPgService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
        |------------------------------------------------------------------
        | Ignite (Partner SDK) client
        |------------------------------------------------------------------
        */
        $this->app->singleton(IgniteClient::class, function () {
            return new IgniteClient(
                config('services.ignite.base_url'),
                config('services.ignite.api_key'),
            );
        });

        /*
        |------------------------------------------------------------------
        | Payment gateway services
        |------------------------------------------------------------------
        */
        $this->app->singleton(AxisPgService::class, function ($app) {
            return new AxisPgService(
                $app['config']->get('services.axispg', [])
            );
        });

        /*
        |------------------------------------------------------------------
        | Placeholders for future gateways
        |------------------------------------------------------------------
        */

        // $this->app->singleton(RazorpayService::class, function ($app) {
        //     return new RazorpayService(
        //         $app['config']->get('services.razorpay', [])
        //     );
        // });

        // $this->app->singleton(HdfcSgService::class, function ($app) {
        //     return new HdfcSgService(
        //         $app['config']->get('services.hdfc_sg', [])
        //     );
        // });

        // $this->app->singleton(HdfcIeService::class, function ($app) {
        //     return new HdfcIeService(
        //         $app['config']->get('services.hdfc_ie', [])
        //     );
        // });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        try {
            if (Schema::hasTable('settings')) {
                $timeout = (int) setting(
                    'customer_session_timeout_minutes',
                    env('SANCTUM_EXPIRATION', 1000)
                );

                Config::set('sanctum.expiration', $timeout);
            }
        } catch (\Throwable $e) {
            // Keep Laravel booting if settings table/query is unavailable.
        }

        RateLimiter::for('distributor-login', function (Request $request) {
            return Limit::perMinute(10)->by('distributor-login');
        });

        /*
        |------------------------------------------------------------------
        | Pending KYC Dashboard Token Guard
        |------------------------------------------------------------------
        | Restricts pending dashboard tokens to the authorized
        | application-status endpoint without changing normal tokens.
        |------------------------------------------------------------------
        */
        \App\Http\Controllers\API\AuthController::installPendingDashboardTokenGuard();
    }
}