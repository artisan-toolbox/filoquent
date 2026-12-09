<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Asset;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Throwable;

/** @internal */
final class ManagedScopes
{
    /** @var list<ManagedScope>|null */
    private ?array $scopes = null;

    /** @return list<ManagedScope> */
    public function all(): array
    {
        if ($this->scopes !== null) {
            return $this->scopes;
        }

        $routes = [];
        $conflicts = [];
        $collect = static function (ManagedScope $scope, string $physical) use (&$routes, &$conflicts): void {
            if (isset($routes[$physical]) && $routes[$physical]->revision !== $scope->revision) {
                $conflicts[$physical] = true;

                return;
            }

            $routes[$physical] = $scope;
        };

        foreach ($this->models() as $name) {
            try {
                $model = $this->model($name);

                if ($model === null) {
                    continue;
                }

                foreach (Persistence::columns($model) as $column) {
                    $collect(...$this->route($model, $column, $name, $column, AsFile::diskFor($model, $column)));
                }
            } catch (Throwable) {
                Log::warning('Filoquent could not resolve a model for maintenance.', ['model' => substr($name, 0, 500)]);
            }
        }

        foreach ((array) config('filoquent.maintenance.aliases', []) as $alias) {
            try {
                throw_unless(is_array($alias) && is_string($alias['to_model'] ?? null) && is_string($alias['to_column'] ?? null)
                    && is_string($alias['from_model'] ?? null) && is_string($alias['from_column'] ?? null),
                    FiloquentException::class, 'Invalid historical owner alias.');
                $model = $this->model(ltrim($alias['to_model'], '\\'));
                throw_unless($model !== null && in_array($alias['to_column'], Persistence::columns($model), true),
                    FiloquentException::class, 'The alias target must be a declared managed file column.');
                $connection = $alias['connection'] ?? null;
                throw_unless($connection === null || $connection === $model->getConnection()->getName(),
                    FiloquentException::class, 'The alias must select its configured writer.');
                $collect(...$this->route($model, $alias['to_column'], ltrim($alias['from_model'], '\\'), $alias['from_column'],
                    $alias['disk'] ?? null, $alias['base_path'] ?? null));
            } catch (Throwable) {
                Log::warning('Filoquent could not verify a historical owner alias.');
            }
        }

        if ($conflicts !== []) {
            Log::warning('Filoquent skipped ambiguous storage routes.', ['routes' => count($conflicts)]);
        }

        return $this->scopes = array_values(array_diff_key($routes, $conflicts));
    }

    public function find(string $revision): ?ManagedScope
    {
        return array_find($this->all(), static fn (ManagedScope $scope): bool => hash_equals($scope->revision, $revision));
    }

    /** @return list<string> */
    private function models(): array
    {
        $configured = (array) config('filoquent.maintenance.models', []);
        $models = array_values(array_filter($configured, is_string(...)));
        $roots = (array) config('filoquent.maintenance.model_paths', []);

        if (is_dir(app_path('Models'))) {
            try {
                $roots += [app()->getNamespace().'Models' => app_path('Models')];
            } catch (Throwable) {
                Log::warning('Filoquent could not resolve the application model namespace.');
            }
        }

        foreach ($roots as $namespace => $directory) {
            if (! is_string($namespace) || ! is_string($directory) || ! is_dir($directory)) {
                Log::warning('Filoquent skipped an invalid model discovery directory.');

                continue;
            }

            $root = realpath($directory);

            if ($root === false) {
                continue;
            }

            try {
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if ($file->isLink() || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }

                    $relative = substr($file->getPathname(), strlen($root) + 1, -4);
                    $class = trim($namespace, '\\').'\\'.str_replace(['/', DIRECTORY_SEPARATOR], '\\', $relative);

                    if (class_exists($class) && (new ReflectionClass($class))->getFileName() === $file->getPathname()) {
                        $models[] = $class;
                    }
                }
            } catch (Throwable) {
                Log::warning('Filoquent could not complete model discovery.');
            }
        }

        return array_values(array_unique($models));
    }

    private function model(string $name): ?Model
    {
        if (! is_subclass_of($name, Model::class) || ! in_array(HasFiloquent::class, class_uses_recursive($name), true)) {
            return null;
        }

        $class = new ReflectionClass($name);

        return $class->isInstantiable() && ($class->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0
            ? $class->newInstance() : null;
    }

    /** @return array{ManagedScope, string} */
    private function route(Model $model, string $column, string $source, string $sourceColumn, ?string $disk = null, ?string $base = null): array
    {
        $connection = $model->getConnection();
        $table = (new PhysicalOwner($connection))->canonical($model->getTable());
        $disk ??= config('filoquent.filesystem') ?? config('filesystems.default');
        $prefix = ($base ?? config('filoquent.base_path')).'/'.Persistence::routeHash($source, $sourceColumn);
        Asset::validatePath($prefix);

        try {
            $diskConfiguration = resolve(StorageAccess::class)->forReading($disk)->getConfig();
        } catch (Throwable) {
            $diskConfiguration = config('filesystems.disks', [])[$disk] ?? null;
            throw_unless(is_array($diskConfiguration), FiloquentException::class, 'The maintenance filesystem is not configured.');
        }

        $diskConfiguration = array_intersect_key($diskConfiguration, array_flip(['driver', 'root', 'prefix', 'bucket', 'endpoint', 'region', 'disk']));
        ksort($diskConfiguration);
        $writer = array_intersect_key($connection->getConfig(), array_flip(['driver', 'database', 'host', 'port', 'search_path', 'schema', 'prefix']));
        $writeConfiguration = $connection->getConfig('write');

        if (is_array($writeConfiguration)) {
            $writer['write'] = array_intersect_key($writeConfiguration, array_flip(['host', 'port', 'database']));
        }
        ksort($writer);
        $physical = hash('sha256', json_encode([$diskConfiguration, $prefix], JSON_THROW_ON_ERROR));
        $revision = hash('sha256', json_encode([
            config('filoquent.maintenance.revision'), $physical, $connection->getName(), $writer,
            $model::class, $table, $column, $model->getKeyName(), $disk,
        ], JSON_THROW_ON_ERROR));

        return [new ManagedScope($connection, $model::class, $table, $column, $model->getKeyName(), $disk, $prefix, $revision), $physical];
    }
}
