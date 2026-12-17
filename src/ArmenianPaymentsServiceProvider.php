<?php

declare(strict_types=1);

namespace OonaTools\ArmenianPayments;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use OonaTools\ArmenianPayments\Support\ReturnUrlSigner;

final class ArmenianPaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/armenian-payments.php',
            'armenian-payments',
        );

        $this->app->singleton(PaymentManager::class, function ($app): PaymentManager {
            return new PaymentManager($app);
        });

        $this->app->alias(PaymentManager::class, 'armenian-payments');

        $this->app->singleton(ReturnUrlSigner::class, function ($app): ReturnUrlSigner {
            $key = $app->bound('config') ? (string) $app->make('config')->get('app.key', '') : '';

            return new ReturnUrlSigner($key);
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/armenian-payments.php' => $this->app->configPath('armenian-payments.php'),
            ], 'armenian-payments-config');
        }

        if ($this->shouldRegisterRoutes()) {
            $this->registerRoutes();
        }
    }

    private function shouldRegisterRoutes(): bool
    {
        if (! $this->app->bound('config')) {
            return false;
        }

        return (bool) $this->app->make('config')->get('armenian-payments.routes.enabled', false) === true;
    }

    private function registerRoutes(): void
    {
        $config = $this->app->make('config');
        $prefix = trim((string) $config->get('armenian-payments.routes.prefix', 'armenian-payments'), '/');
        $middleware = $config->get('armenian-payments.routes.middleware', []);

        Route::group([
            'prefix' => $prefix,
            'middleware' => is_array($middleware) ? $middleware : [],
        ], function (): void {
            $this->loadRoutesFrom(__DIR__ . '/../routes/armenian-payments.php');
        });
    }
}
