<?php

namespace Fleetbase\Dhl\Providers;

use Fleetbase\Dhl\Carrier\DhlExpressCarrier;
use Illuminate\Support\ServiceProvider;

class DhlServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
        // the carrier framework is Fleetbase's own (core-api); an older core without it has nowhere to put a carrier
        if (class_exists(\Fleetbase\Carriers\Carriers::class)) {
            \Fleetbase\Carriers\Carriers::register(DhlExpressCarrier::class);
        }
    }
}
