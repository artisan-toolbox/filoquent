<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Maintenance\Inventory;
use ArtisanToolbox\Filoquent\Support\ManagedIndex;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use ArtisanToolbox\Filoquent\Support\Persistence;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\Eloquent\Model;

#[Description('Verify a historical owner alias and its destination without changing data')]
#[Signature('filoquent:verify-owner-rename'.self::INPUT.' {--owner-key=* : Verify a known owner and its original stored files}')]
final class VerifyOwnerRenameCommand extends OwnerRenameCommand
{
    protected function runRename(Model $model, array $alias): int
    {
        $prefix = $alias['base_path'].'/'.Persistence::routeHash($alias['from_model'], $alias['from_column']);
        $matches = array_filter(resolve(ManagedScopes::class)->all(), static fn (ManagedScope $scope): bool => $scope->prefix === $prefix && $scope->disk === $alias['disk']
            && $scope->model === $alias['to_model'] && $scope->column === $alias['to_column'] && $scope->connection->getName() === $model->getConnection()->getName());
        throw_unless(count($matches) === 1, FiloquentException::class, 'The historical alias does not resolve to exactly one verified destination for this disk.');
        $scope = reset($matches);
        $scope->assertReadable();
        resolve(Inventory::class)->assertAvailable($scope);
        throw_unless(ManagedIndex::ready($scope->connection, $scope->table, $scope->column), FiloquentException::class, 'The destination lookup index is missing or invalid.');

        foreach ((array) $this->option('owner-key') as $key) {
            $value = $scope->connection->table($scope->table)->useWritePdo()->where($scope->primaryKey, $key)->value($scope->column);
            $assets = AsFile::decode($value);
            throw_if($assets === null, FiloquentException::class, 'A supplied owner has no stored manifest.');
            foreach ($assets->all() as $asset) {
                throw_unless($asset->filesystem === $scope->disk && str_starts_with($asset->path, $scope->prefix.'/') && $asset->exists(), FiloquentException::class, 'A supplied owner has an unverified historical asset.');
            }
        }
        $this->info('Verified the historical route, target index, and all supplied owner references.');

        return self::SUCCESS;
    }
}
