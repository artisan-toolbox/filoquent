<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use ArtisanToolbox\Filoquent\Asset;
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

    public function matches(?Asset $asset): bool
    {
        return $asset !== null
            && $asset->filesystem === $this->asset->filesystem
            && $asset->path === $this->asset->path;
    }
}
