<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Asset;
use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/** @internal */
final class Persistence
{
    /** @var array<string, string|null> */
    private array $published = [];

    public static function subpath(Model $model, string $attribute): string
    {
        $prefix = config('filoquent.base_path').'/'.self::routeHash($model::class, $attribute);
        Asset::validatePath($prefix);

        return $prefix;
    }

    public static function routeHash(string $model, string $attribute): string
    {
        return hash('sha1', ltrim($model, '\\').'::'.$attribute);
    }

    /** @return list<string> */
    public static function columns(Model $model): array
    {
        return array_keys(array_filter($model->getCasts(), static fn (string $cast): bool => explode(':', $cast, 2)[0] === AsFile::class));
    }

    public static function row(Model $model): Builder
    {
        return $model->getConnection()->table($model->getTable())->useWritePdo()
            ->where($model->getKeyName(), self::ownerKey($model));
    }

    public static function ownerKey(Model $model): mixed
    {
        return $model->getRawOriginal($model->getKeyName()) ?? ($model->getAttributes()[$model->getKeyName()] ?? null);
    }

    /**
     * @param  array<string, PendingUpload>  $pending
     * @return array<string, string|null>
     */
    public function prepare(Model $model, array $pending): array
    {
        $current = $model->exists ? self::row($model)->lockForUpdate()->first(array_unique([...array_keys($pending), $model->getKeyName()])) : null;

        if ($model->exists) {
            $original = $model->getRawOriginal();
            foreach ($pending as $key => $assignment) {
                throw_if($current === null || ! array_key_exists($key, $original)
                    || ! self::manifestsMatch($original[$key], $current->{$key}), FiloquentException::class, "Reload {$key} before changing a missing or stale file attribute.");
            }

            if ($current !== null) {
                self::syncOwnerKey($model, $current->{$model->getKeyName()});
            }
        }

        $prepared = [];
        foreach ($pending as $key => $assignment) {
            if ($assignment->existing !== null) {
                $prepared[$key] = $this->extend($model, $key, $assignment, $current?->{$key});

                continue;
            }

            $prepared[$key] = null;

            if ($assignment->upload === null) {
                continue;
            }

            $id = (string) Str::uuid();
            $filesystem = $assignment->disk ?? config('filoquent.filesystem') ?? config('filesystems.default');
            $manifest = new ManagedManifest(self::subpath($model, $key), $id, $filesystem, $assignment->writeOptions);
            PublicationGuard::take($model->getConnection(), $id, $model->getTable(), $model->getKeyName());

            $assets = resolve(FileWriter::class)->store(
                $assignment->upload, $filesystem, $manifest->directory(),
                $assignment->naming, $assignment->name, $assignment->middleware, $manifest->writeOptions,
            );
            $prepared[$key] = $manifest->encode($assets);
        }

        $this->published = array_replace($this->published, $prepared);

        return $prepared;
    }

    private function extend(Model $model, string $key, PendingUpload $assignment, mixed $raw): string
    {
        $existing = $assignment->existing ?? throw new FiloquentException('Regeneration requires an existing manifest.');
        $manifest = ManagedManifest::fromAssets($existing, ManagedManifest::writeOptionsFrom($raw));
        PublicationGuard::take($model->getConnection(), $manifest->upload, $model->getTable(), $model->getKeyName());
        $currentHash = self::routeHash($model::class, $key);

        if (basename($manifest->root) !== $currentHash) {
            $scope = array_find(resolve(ManagedScopes::class)->all(), fn (ManagedScope $route): bool => $route->model === $model::class
                && $route->column === $key && $route->connection === $model->getConnection() && $route->disk === $manifest->disk && $route->prefix === $manifest->root);
            throw_if($scope === null, FiloquentException::class, 'Register the historical owner route before regenerating variants.');
        }

        $connection = $model->getConnection();

        if (ManagedIndex::supports($connection)) {
            $table = $model->getTable();
            $indexed = $connection->getDriverName() !== 'mysql' || ManagedIndex::ready($connection, $table, $key);
            $matches = ManagedIndex::lookup($connection, $table, $key, [$manifest->upload], $indexed);
            throw_if(count($matches) > 1, FiloquentException::class, 'An upload referenced by multiple owners cannot regenerate variants.');
        }
        $additions = resolve(FileWriter::class)->storeMissing(
            $existing, $assignment->keys, $manifest->directory().'/variants/'.Str::uuid(),
            $assignment->middleware ?? throw new FiloquentException('Regeneration requires middleware.'), $assignment->source, $manifest->writeOptions,
        );

        $merged = $existing->all();
        foreach ($additions?->all() ?? [] as $variant => $asset) {
            $merged[$variant] = new Asset($asset->filesystem, $asset->path, false);
        }

        return $manifest->encode(new Assets($merged));
    }

    public function finish(Model $model): void
    {
        if ($this->published === []) {
            return;
        }

        $current = self::row($model)->lockForUpdate()->first(array_unique([...array_keys($this->published), $model->getKeyName()]));

        if ($current !== null) {
            self::syncOwnerKey($model, $current->{$model->getKeyName()});
        }
        foreach ($this->published as $key => $manifest) {
            throw_if($current === null || ! self::manifestsMatch($current->{$key}, $manifest), FiloquentException::class, "The model did not persist the expected {$key} manifest.");
        }
    }

    private static function manifestsMatch(mixed $left, mixed $right): bool
    {
        return AsFile::matches(AsFile::decode($left), AsFile::decode($right))
            && ManagedManifest::writeOptionsFrom($left)->toArray() === ManagedManifest::writeOptionsFrom($right)->toArray();
    }

    private static function syncOwnerKey(Model $model, mixed $key): void
    {
        $model->setRawAttributes(array_replace($model->getAttributes(), [$model->getKeyName() => $key]));
        $model->syncOriginalAttribute($model->getKeyName());
    }
}
