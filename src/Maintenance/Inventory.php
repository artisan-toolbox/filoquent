<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Maintenance;

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use ArtisanToolbox\Filoquent\Support\ManagedStorage;
use ArtisanToolbox\Filoquent\Support\StorageAccess;
use Generator;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;
use Throwable;

/** @internal */
final readonly class Inventory
{
    private const int PageSize = 1000;

    public function __construct(private StorageAccess $storage) {}

    public function assertAvailable(ManagedScope $scope): void
    {
        $disk = $this->storage->forReading($scope->disk);

        if ($disk instanceof AwsS3V3Adapter) {
            $response = ManagedStorage::s3($disk, 'listObjectsV2', ['Prefix' => $disk->path($scope->prefix).'/', 'MaxKeys' => 1]);
            throw_unless(is_bool($response['IsTruncated'] ?? null), FiloquentException::class, 'The S3 scope is not available for verification.');
        }
    }

    /** @return list<string> */
    public function partitions(ManagedScope $scope): array
    {
        return $this->storage->forReading($scope->disk) instanceof AwsS3V3Adapter
            ? str_split('0123456789abcdef')
            : [''];
    }

    /**
     * @return Generator<int, array{keys: list<string>, cursor: ?string, complete: bool}>
     */
    public function pages(ManagedScope $scope, string $partition, ?string $cursor, ?int $deadline = null): Generator
    {
        if ($this->expired($deadline)) {
            yield ['keys' => [], 'cursor' => $cursor, 'complete' => false];

            return;
        }

        $disk = $this->storage->forReading($scope->disk);

        if ($disk instanceof AwsS3V3Adapter) {
            yield from $this->s3($scope, $disk, $partition, $cursor);

            return;
        }

        yield from $this->directories($scope, $disk, $cursor, $deadline);
    }

    /** @return Generator<int, array{keys: list<string>, cursor: ?string, complete: bool}> */
    private function s3(ManagedScope $scope, AwsS3V3Adapter $disk, string $partition, ?string $cursor): Generator
    {
        throw_unless(preg_match('/\A[0-9a-f]\z/', $partition) === 1, FiloquentException::class, 'A single hexadecimal S3 partition is required.');
        $prefix = $disk->path($scope->prefix).'/'.$partition;
        $mounted = $disk->path('');
        $position = $cursor === null ? [] : json_decode($cursor, true, flags: JSON_THROW_ON_ERROR);
        $token = $position['token'] ?? null;
        $last = $position['last'] ?? null;
        throw_unless($cursor === null || (is_string($token) && $token !== '' && is_string($last) && str_starts_with($last, $prefix)),
            FiloquentException::class, 'The S3 listing checkpoint does not belong to this partition.');

        do {
            $parameters = ['Prefix' => $prefix, 'MaxKeys' => self::PageSize];

            try {
                $response = ManagedStorage::s3($disk, 'listObjectsV2', $parameters + ($token === null ? [] : ['ContinuationToken' => $token]));
            } catch (Throwable $failure) {
                throw_if($last === null || ! is_callable([$failure, 'getAwsErrorCode']) || ! in_array($failure->getAwsErrorCode(), ['InvalidArgument', 'InvalidToken'], true), $failure);

                $response = ManagedStorage::s3($disk, 'listObjectsV2', $parameters + ['StartAfter' => $last]);
            }

            $objects = $response['Contents'] ?? [];
            $truncated = $response['IsTruncated'] ?? null;
            $next = $response['NextContinuationToken'] ?? null;
            throw_unless(is_array($objects) && is_bool($truncated) && count($objects) <= self::PageSize
                && (! $truncated || ($objects !== [] && is_string($next) && $next !== '' && $next !== $token)), FiloquentException::class, 'The S3 listing was incomplete.');

            $keys = [];
            foreach ($objects as $object) {
                $key = is_array($object) ? ($object['Key'] ?? null) : null;
                throw_unless(is_string($key) && str_starts_with($key, $prefix) && ($last === null || strcmp($key, $last) > 0),
                    FiloquentException::class, 'An S3 listing entry was outside its ordered scope.');
                $keys[] = substr($key, strlen($mounted));
                $last = $key;
            }

            $token = $truncated ? $next : null;
            $cursor = $token === null ? null : json_encode(['token' => $token, 'last' => $last], JSON_THROW_ON_ERROR);
            yield ['keys' => $keys, 'cursor' => $cursor, 'complete' => ! $truncated];
        } while ($token !== null);
    }

    /** @return Generator<int, array{keys: list<string>, cursor: ?string, complete: bool}> */
    private function directories(ManagedScope $scope, FilesystemAdapter $disk, ?string $cursor, ?int $deadline): Generator
    {
        $driver = $disk->getDriver();
        $seenCursor = $cursor === null;
        $keys = [];
        $completed = $cursor;
        foreach ($driver->listContents($scope->prefix, false) as $entry) {
            if ($this->expired($deadline)) {
                yield ['keys' => $keys, 'cursor' => $completed, 'complete' => false];

                return;
            }

            $directory = $entry->path();
            $id = substr($directory, strlen($scope->prefix) + 1);

            if (! $entry->isDir() || ! str_starts_with($directory, $scope->prefix.'/') || ! Str::isUuid($id, 4) || $id !== strtolower($id)) {
                continue;
            }

            if (! $seenCursor) {
                $seenCursor = $id === $cursor;

                continue;
            }
            foreach ($driver->listContents($directory, true) as $object) {
                if ($this->expired($deadline)) {
                    yield ['keys' => $keys, 'cursor' => $completed, 'complete' => false];

                    return;
                }

                if (! $object->isFile()) {
                    continue;
                }

                if (count($keys) === self::PageSize) {
                    yield ['keys' => $keys, 'cursor' => $completed, 'complete' => false];
                    $keys = [];
                }
                $keys[] = $object->path();
            }
            $completed = $id;
        }

        if (! $seenCursor) {
            // A removed directory cannot serve as a checkpoint on a portable iterator.
            yield from $this->directories($scope, $disk, null, $deadline);

            return;
        }

        yield ['keys' => $keys, 'cursor' => $completed, 'complete' => true];
    }

    /** @phpstan-impure */
    private function expired(?int $deadline): bool
    {
        return $deadline !== null && time() >= $deadline;
    }
}
