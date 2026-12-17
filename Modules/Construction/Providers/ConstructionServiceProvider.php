<?php

namespace Modules\Construction\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Construction\Console\CostAlertsCommand;

/** Module B - Construction Management. Registered only when MODULE_CONSTRUCTION=true. */
class ConstructionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([CostAlertsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('construction:cost-alerts')->dailyAt('18:30');
        });
    }
}