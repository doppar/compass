<?php

namespace Doppar\Compass;

use Doppar\Compass\Console\FlushCommand;
use Doppar\Compass\Console\ImportCommand;
use Doppar\Compass\Console\IndexCommand;
use Phaseolies\Launchers\GhostableLauncher;
use Phaseolies\Launchers\ServiceLauncher;
use Phaseolies\Signals\Contracts\SignalBusInterface;

class CompassLauncher extends ServiceLauncher implements GhostableLauncher
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfig(__DIR__ . '/config/compass.php', 'compass');

        $this->app->singleton(CompassManager::class, fn(): CompassManager => new CompassManager(
            $this->app->has(SignalBusInterface::class) ? app(SignalBusInterface::class) : null
        ));
        $this->app->alias(CompassManager::class, 'compass');
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function launch(): void
    {
        $this->publishes([
            __DIR__ . '/config/compass.php' => config_path('compass.php'),
        ], 'config');

        $this->commands([
            ImportCommand::class,
            FlushCommand::class,
            IndexCommand::class,
        ]);
    }

    /**
     * Get the services that should ghost-load this launcher.
     *
     * @return array<int, string>
     */
    public function ghosts(): array
    {
        return [
            'compass',
            CompassManager::class,
        ];
    }
}
