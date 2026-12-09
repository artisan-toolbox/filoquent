<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Filoquent;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use ArtisanToolbox\Filoquent\Support\StorageAccess;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Throwable;

#[Description('Show Filoquent configuration and discovered maintenance routes')]
#[Signature('filoquent:status {--connection= : Database writer connection} {--routes : List discovered maintenance routes}')]
final class StatusCommand extends Command
{
    public function handle(ManagedScopes $routes): int
    {
        $name = $this->input->getOption('connection') ?? config('database.default');

        if (! is_string($name) || $name === '' || str_contains($name, '::')) {
            $this->error('Supply a configured writer connection.');

            return self::INVALID;
        }

        Log::info('Filoquent status started.');
        $this->info('Filoquent '.Filoquent::VERSION);
        $disk = config('filoquent.filesystem') ?? config('filesystems.default');
        $this->line('Disk: '.$disk);
        $this->line('Base path: '.config('filoquent.base_path', 'assets'));
        $this->line('Connection: '.$name);

        $storage = $this->storageAvailable($disk);
        $this->line('Storage: '.($storage ? 'Accessible (read probe)' : 'Unavailable'));

        try {
            $schema = DB::connection($name)->getSchemaBuilder();
            $ready = $schema->hasTable('filoquent_quarantine') && $schema->hasTable('filoquent_assetless');
            $scopes = array_filter($routes->all(), static fn (ManagedScope $scope): bool => $scope->connection->getName() === $name);
            $this->line('Tables: '.($ready ? 'Installed' : 'Run the maintenance migration'));
            $this->line('Discovered routes: '.count($scopes));

            if ($this->option('routes')) {
                foreach ($scopes as $scope) {
                    $this->line($scope->revision.' '.$scope->model.'::'.$scope->column.' '.$scope->disk.' '.$scope->prefix);
                }
            }
        } catch (Throwable) {
            $ready = false;
            $this->error('Maintenance tables or routes are unavailable.');
        }

        $healthy = $storage && $ready;
        Log::log($healthy ? 'info' : 'warning', 'Filoquent status completed.', ['storage' => $storage, 'maintenance' => $ready]);

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    private function storageAvailable(string $name): bool
    {
        try {
            $disk = resolve(StorageAccess::class)->forReading($name);
            $disk->getDriver()->fileExists('.filoquent-status-'.Str::uuid());

            if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
                return is_readable($disk->getConfig()['root']) && is_writable($disk->getConfig()['root']);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
