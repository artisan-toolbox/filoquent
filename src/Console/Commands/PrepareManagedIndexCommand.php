<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\ManagedIndex;
use ArtisanToolbox\Filoquent\Support\ManagedManifest;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

#[Description('Prepare historical manifests for the managed lookup index without changing file paths')]
#[Signature('filoquent:prepare-index {scope : Discovered route revision} {--after= : Continue after this owner key} {--limit=1000 : Maximum owners to inspect} {--apply : Update verified historical JSON manifests}')]
final class PrepareManagedIndexCommand extends Command
{
    public function handle(ManagedScopes $scopes): int
    {
        $revision = $this->input->getArgument('scope');
        $after = $this->option('after');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        $scope = is_string($revision) ? $scopes->find($revision) : null;

        if ($scope === null || $limit === false) {
            $this->error('Supply a discovered route revision and a limit between 1 and 10000.');

            return self::INVALID;
        }

        try {
            $scope->assertReadable();
            throw_unless(ManagedIndex::ready($scope->connection, $scope->table, $scope->column), FiloquentException::class, 'Add the managed UUID index before preparing historical manifests.');
            $query = $scope->owners()->whereNotNull($scope->column)->orderBy($scope->primaryKey)->limit($limit);

            if ($after !== null) {
                $query->where($scope->primaryKey, '>', $after);
            }

            $changed = $failed = 0;
            $cursor = null;
            $apply = (bool) $this->option('apply');
            foreach ($query->get([$scope->primaryKey, $scope->column]) as $row) {
                $cursor = $row->{$scope->primaryKey};

                try {
                    $prepared = $this->historicalManifest($row->{$scope->column});

                    if ($prepared !== null && $apply) {
                        $prepared = $this->update($scope, $cursor);
                    }
                    $changed += $prepared !== null ? 1 : 0;
                } catch (Throwable) {
                    $failed++;
                }
            }

            $this->info(sprintf('%d historical manifests %s. %d inconclusive.', $changed, $apply ? 'prepared' : 'ready to prepare', $failed));

            if (is_string($cursor) || is_int($cursor)) {
                $this->line('Last owner key: '.json_encode((string) $cursor, JSON_INVALID_UTF8_SUBSTITUTE));
            }

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Unable to prepare the selected writer route.');

            return self::FAILURE;
        }
    }

    private function update(ManagedScope $scope, mixed $key): ?string
    {
        return $scope->connection->transaction(function () use ($scope, $key): ?string {
            $owner = $scope->owners()->where($scope->primaryKey, $key);
            $row = $owner->lockForUpdate()->first([$scope->column]);
            $prepared = $this->historicalManifest($row?->{$scope->column});

            if ($prepared !== null) {
                $owner->update([$scope->column => $prepared]);
            }

            return $prepared;
        });
    }

    private function historicalManifest(mixed $raw): ?string
    {
        $assets = AsFile::decode($raw);

        if ($assets === null || (is_string($raw) && (json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['format'] ?? null) === 2)) {
            return null;
        }

        $manifest = ManagedManifest::fromAssets($assets);
        throw_unless(Str::isUuid($manifest->upload, 7), FiloquentException::class, 'Only verified beta upload paths can be normalized.');

        return $manifest->encode($assets);
    }
}
