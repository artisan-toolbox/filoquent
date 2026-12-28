<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent;

use ArtisanToolbox\Filoquent\Console\Commands\GarbageCollectCommand;
use ArtisanToolbox\Filoquent\Console\Commands\HealthCommand;
use ArtisanToolbox\Filoquent\Console\Commands\MakeMiddlewareCommand;
use ArtisanToolbox\Filoquent\Console\Commands\MakeOwnerRenameCommand;
use ArtisanToolbox\Filoquent\Console\Commands\PrepareManagedIndexCommand;
use ArtisanToolbox\Filoquent\Console\Commands\PruneCommand;
use ArtisanToolbox\Filoquent\Console\Commands\StatusCommand;
use ArtisanToolbox\Filoquent\Console\Commands\VerifyOwnerRenameCommand;
use ArtisanToolbox\Filoquent\Console\Commands\VerifyQuarantineCommand;
use ArtisanToolbox\Filoquent\Support\ManagedIndex;
use Illuminate\Support\ServiceProvider;

class FiloquentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/filoquent.php', 'filoquent');
        $this->app->singleton(Filoquent::class);
    }

    public function boot(): void
    {
        ManagedIndex::register();
        $migrations = __DIR__.'/../database/migrations';
        $this->loadMigrationsFrom($migrations);
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'filoquent');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'filoquent');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/filoquent.php' => config_path('filoquent.php'),
        ], ['filoquent', 'filoquent-config']);

        $this->publishes([
            $migrations => database_path('migrations'),
        ], 'filoquent-migrations');

        $this->commands([
            GarbageCollectCommand::class, HealthCommand::class, MakeMiddlewareCommand::class, MakeOwnerRenameCommand::class,
            PrepareManagedIndexCommand::class, PruneCommand::class, StatusCommand::class, VerifyOwnerRenameCommand::class, VerifyQuarantineCommand::class,
        ]);
    }
}
