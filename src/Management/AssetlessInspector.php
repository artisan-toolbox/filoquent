<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use ArtisanToolbox\Filoquent\Asset;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use ArtisanToolbox\Filoquent\Support\ManagedStorage;
use ArtisanToolbox\Filoquent\Support\StorageAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Throwable;

/** @internal */
final class AssetlessInspector
{
    /** @var array<string, FilesystemAdapter|null> */
    private array $readers = [];

    /** @var array<string, true> */
    private array $verifiedScopes = [];

    /** @var array<string, bool> */
    private array $verifiedBuckets = [];

    public function __construct(private readonly StorageAccess $storage) {}

    /**
     * @return array{
     *   cursor: string|null, through: string|null, complete: bool,
     *   counts: array{owners: int, checked: int, missing: int, acknowledged: int, restored: int, errors: int}
     * }
     */
    public function scan(ManagedScope $scope, ?string $after, ?string $through, int $limit, bool $apply): array
    {
        $this->assertReadable($scope);
        $this->verifiedBuckets = [];
        $counts = ['owners' => 0, 'checked' => 0, 'missing' => 0, 'acknowledged' => 0, 'restored' => 0, 'errors' => 0];

        $query = $scope->owners();
        $upper = $through ?? $this->ownerKey((clone $query)->orderByDesc($scope->primaryKey)->value($scope->primaryKey));

        if ($upper === null) {
            return ['cursor' => $after, 'through' => null, 'complete' => true, 'counts' => $counts];
        }

        $query->where($scope->primaryKey, '<=', $upper);

        if ($after !== null) {
            $query->where($scope->primaryKey, '>', $after);
        }

        $rows = $query->orderBy($scope->primaryKey)->limit($limit + 1)->get([$scope->primaryKey, $scope->column]);
        $references = [];
        $cursor = $after;
        foreach ($rows->take($limit) as $row) {
            $key = $this->ownerKey($row->{$scope->primaryKey});
            throw_if($key === null, FiloquentException::class, 'An asset owner requires a single scalar primary key.');
            $cursor = $key;
            $counts['owners']++;

            try {
                foreach (AsFile::decode($row->{$scope->column})?->all() ?? [] as $variant => $asset) {
                    $reference = new AssetlessReference($scope, $key, (string) $variant, $asset);
                    $references[$reference->id] = $reference;
                }
            } catch (FiloquentException) {
                $counts['errors']++;
            }
        }

        $existing = [];
        foreach (array_chunk(array_keys($references), 250) as $ids) {
            foreach ($this->issues($scope)->whereIn('id', $ids)->pluck('id') as $id) {
                $existing[$id] = true;
            }
        }

        foreach ($references as $reference) {
            try {
                $present = $this->exists($reference->asset);
                $counts['checked']++;
                $known = isset($existing[$reference->id]);

                if ($present && ! $known) {
                    continue;
                }

                $result = $scope->connection->transaction(fn (): ?string => $this->confirm(
                    $scope, $reference, $present, $known, $apply,
                ));

                if ($result !== null) {
                    $counts[$result]++;
                }
            } catch (Throwable) {
                $counts['errors']++;
            }
        }

        return ['cursor' => $cursor, 'through' => $upper, 'complete' => $rows->count() <= $limit, 'counts' => $counts];
    }

    /**
     * Review existing findings independently so that changed, cleared, or deleted owners disappear from the panel.
     *
     * @return array{
     *   cursor: string|null, through: string|null, complete: bool,
     *   counts: array{owners: int, checked: int, missing: int, acknowledged: int, restored: int, errors: int}
     * }
     */
    public function revisit(ManagedScope $scope, ?string $after, ?string $through, int $limit, bool $apply): array
    {
        $this->assertReadable($scope);
        $this->verifiedBuckets = [];
        $counts = ['owners' => 0, 'checked' => 0, 'missing' => 0, 'acknowledged' => 0, 'restored' => 0, 'errors' => 0];
        $query = $this->issues($scope)->where('route', $scope->revision);
        /** @var string|null $upper */
        $upper = $through ?? (clone $query)->orderByDesc('id')->value('id');

        if ($upper === null) {
            return ['cursor' => $after, 'through' => null, 'complete' => true, 'counts' => $counts];
        }

        $query->where('id', '<=', $upper);

        if ($after !== null) {
            $query->where('id', '>', $after);
        }

        $rows = $query->orderBy('id')->limit($limit + 1)->get(['id', 'owner', 'variant', 'disk', 'path']);
        $cursor = $after;
        foreach ($rows->take($limit) as $row) {
            /** @var string $cursor */
            $cursor = $row->id;

            try {
                $reference = new AssetlessReference($scope, $row->owner, $row->variant, new Asset($row->disk, $row->path));
                throw_if($reference->id !== $cursor, FiloquentException::class, 'The assetless reference identity is invalid.');
                $owner = $scope->owners()->where($scope->primaryKey, $reference->owner)->first([$scope->column]);
                $current = AsFile::decode($owner->{$scope->column} ?? null)?->get($reference->variant);
                $present = $reference->matches($current) ? $this->exists($reference->asset) : null;
                $counts['checked']++;

                $result = $scope->connection->transaction(fn (): ?string => $this->confirm(
                    $scope, $reference, $present, true, $apply,
                ));

                if ($result !== null) {
                    $counts[$result]++;
                }
            } catch (Throwable) {
                $counts['errors']++;
            }
        }

        return ['cursor' => $cursor, 'through' => $upper, 'complete' => $rows->count() <= $limit, 'counts' => $counts];
    }

    /** @return 'missing'|'acknowledged'|'restored'|null */
    private function confirm(ManagedScope $scope, AssetlessReference $reference, ?bool $present, bool $known, bool $apply): ?string
    {
        $owner = $scope->owners()->where($scope->primaryKey, $reference->owner)->lockForUpdate()->first([$scope->column]);
        $current = AsFile::decode($owner->{$scope->column} ?? null)?->get($reference->variant);
        $issue = $this->issues($scope)->where('id', $reference->id);

        if (! $reference->matches($current) || $present === true) {
            if (! $known) {
                return null;
            }

            if ($apply) {
                $issue->delete();
            }

            return 'restored';
        }

        if ($present === null) {
            return null;
        }

        if ($apply) {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            $this->issues($scope)->upsert([
                'id' => $reference->id,
                'route' => $scope->revision,
                'owner' => $reference->owner,
                'variant' => $reference->variant,
                'disk' => $reference->asset->filesystem,
                'path' => $reference->asset->path,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ], ['id'], ['route', 'last_seen_at']);
        }

        return $issue->value('acknowledged_at') === null ? 'missing' : 'acknowledged';
    }

    private function exists(Asset $asset): bool
    {
        if (! array_key_exists($asset->filesystem, $this->readers)) {
            $this->readers[$asset->filesystem] = null;
            $this->readers[$asset->filesystem] = $this->storage->forReading($asset->filesystem);
        }

        $reader = $this->readers[$asset->filesystem];
        throw_if($reader === null, FiloquentException::class, 'The asset filesystem is unavailable.');

        if ($reader->fileExists($asset->path)) {
            return true;
        }

        if ($reader instanceof AwsS3V3Adapter) {
            if (! array_key_exists($asset->filesystem, $this->verifiedBuckets)) {
                $this->verifiedBuckets[$asset->filesystem] = false;
                ManagedStorage::s3($reader, 'headBucket', []);
                $this->verifiedBuckets[$asset->filesystem] = true;
            }

            throw_unless($this->verifiedBuckets[$asset->filesystem], FiloquentException::class, 'The asset bucket is unavailable.');
        } elseif ($reader->getAdapter() instanceof LocalFilesystemAdapter) {
            $root = $reader->getConfig()['root'] ?? null;
            throw_unless(is_string($root) && is_dir($root), FiloquentException::class, 'The asset filesystem root is unavailable.');
        }

        return false;
    }

    private function assertReadable(ManagedScope $scope): void
    {
        throw_unless($scope->connection->transactionLevel() === 0, FiloquentException::class, 'Health checks must run outside a database transaction.');

        if (! isset($this->verifiedScopes[$scope->revision])) {
            $scope->assertReadable();
            $this->verifiedScopes[$scope->revision] = true;
        }
    }

    private function issues(ManagedScope $scope): Builder
    {
        return $scope->connection->table('filoquent_assetless')->useWritePdo();
    }

    private function ownerKey(mixed $key): ?string
    {
        return is_string($key) || is_int($key) ? (string) $key : null;
    }
}
