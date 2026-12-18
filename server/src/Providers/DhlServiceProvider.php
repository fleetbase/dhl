<?php

namespace Fleetbase\Dhl\Providers;

use Fleetbase\Dhl\Pallet\DhlExpressCarrier;
use Illuminate\Support\ServiceProvider;

class DhlServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
        // Pallet is optional: without it there is nowhere to show a carrier
        if (class_exists(\Fleetbase\Pallet\Carriers\Carriers::class)) {
            \Fleetbase\Pallet\Carriers\Carriers::register(DhlExpressCarrier::class);
        }
    }
}
