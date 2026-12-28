<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use ArtisanToolbox\Filoquent\Asset;
use ArtisanToolbox\Filoquent\Maintenance\Collector;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use ArtisanToolbox\Filoquent\Support\ManagedStorage;
use ArtisanToolbox\Filoquent\Support\StorageAccess;
use Illuminate\Database\Connection;
use Throwable;

/** @internal */
final readonly class FindingLink
{
    public function __construct(
        private ManagedScopes $scopes,
        private Collector $collector,
        private ManagedStorage $storage,
        private StorageAccess $access,
    ) {}

    public function url(Connection $connection, string $report, string $id): ?string
    {
        $table = match ($report) {
            'quarantine' => 'filoquent_quarantine',
            'assetless' => 'filoquent_assetless',
            default => abort(404),
        };
        $row = $connection->table($table)->useWritePdo()->where('id', $id)->first();
        abort_if($row === null || $row->id !== $id, 404);

        try {
            $scope = $this->scopes->find($row->route);

            if ($scope === null || $scope->connection !== $connection) {
                return null;
            }

            $asset = new Asset($row->disk, $row->path);

            if ($report === 'quarantine') {
                $this->collector->assertCandidate($scope, $row);

                if ($this->storage->proof($asset->filesystem, $asset->path) !== $row->proof) {
                    return null;
                }
            } else {
                $scope->assertReadable(fresh: true);
                $reference = new AssetlessReference($scope, $row->owner, $row->variant, $asset);

                if ($reference->id !== $id || ! $reference->matchesCurrent($scope)) {
                    return null;
                }
            }

            $disk = $this->access->forReading($asset->filesystem);

            if (! $disk->providesTemporaryUrls() || ! $disk->fileExists($asset->path)) {
                return null;
            }

            return $disk->temporaryUrl($asset->path, now()->addMinutes(5));
        } catch (Throwable) {
            return null;
        }
    }
}
