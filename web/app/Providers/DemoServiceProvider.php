<?php

namespace App\Providers;

use App\Demo\Demo;
use App\Demo\DemoRegistry;
use App\Enums\PaymentGateway;
use App\Enums\RegistryBackend;
use App\Payments\Gateways;
use App\Payments\Gateways\DemoGateway;
use App\Registry\BackendManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;

/**
 * Turns the shop into a demo (P76) when Demo::on() says so. It comes after AppServiceProvider and replaces every registry and
 * every way to pay, so nothing a demo does reaches a company outside, whatever credentials Settings holds. Its emails stay in
 * its own mailbox (SettingsServiceProvider).
 */
class DemoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        self::start($this->app);
    }

    public static function start(Container $app): void
    {
        if (! Demo::on()) {
            return;
        }

        $backends = $app->make(BackendManager::class);

        foreach (RegistryBackend::cases() as $backend) {
            $backends->extend($backend, fn (Container $app): DemoRegistry => $app->make(DemoRegistry::class));
        }

        $gateways = $app->make(Gateways::class);
        $gateways->keepOnly(PaymentGateway::AccountCredit);
        $gateways->extend(PaymentGateway::Demo, fn (Container $app): DemoGateway => $app->make(DemoGateway::class));
    }
}
