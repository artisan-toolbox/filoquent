<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use ArtisanToolbox\Filoquent\Asset;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Support\ManagedScope;

/** @internal */
final readonly class AssetlessReference
{
    public string $id;

    public function __construct(ManagedScope $scope, public string $owner, public string $variant, public Asset $asset)
    {
        $this->id = hash('sha256', implode("\0", [
            $scope->connection->getName(),
            $scope->table,
            $scope->column,
            $owner,
            $variant,
            $asset->filesystem,
            $asset->path,
        ]));
    }

    public function matchesCurrent(ManagedScope $scope, bool $lock = false): bool
    {
        $query = $scope->owners()->where($scope->primaryKey, $this->owner);

        if ($lock) {
            $query->lockForUpdate();
        }
        $owner = $query->first([$scope->column]);
        $asset = AsFile::decode($owner->{$scope->column} ?? null)?->get($this->variant);

        return $asset !== null
            && $asset->filesystem === $this->asset->filesystem
            && $asset->path === $this->asset->path;
    }
}
