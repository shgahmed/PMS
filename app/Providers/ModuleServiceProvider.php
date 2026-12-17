<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Registers the Core module (always) and every other module that is switched
 * on in config/cpms.php  (feature flag per module).
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->register(\Modules\Core\Providers\CoreServiceProvider::class);

        foreach (config('cpms.modules', []) as $module => $enabled) {
            if (! $enabled) {
                continue;
            }

            $provider = 'Modules\\'.ucfirst($module).'\\Providers\\'.ucfirst($module).'ServiceProvider';

            if (class_exists($provider)) {
                $this->app->register($provider);
            }
        }
    }
}
