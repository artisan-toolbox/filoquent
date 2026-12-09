<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Asset;
use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Enums\FileVisibility;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Throwable;

/** @internal */
final class ManagedStorage
{
    private const string MARKER = '.filoquent-owned';

    /** @param resource $stream */
    public function put(Asset $asset, mixed $stream, FileWriteOptions $writeOptions): bool
    {
        $disk = Storage::disk($asset->filesystem);
        $options = $writeOptions->toArray();
        throw_if(! $disk instanceof AwsS3V3Adapter && (isset($options['CacheControl']) || isset($options['ContentDisposition'])),
            FiloquentException::class, 'A native S3 disk is required to set Cache-Control or Content-Disposition.');

        if ($disk instanceof AwsS3V3Adapter && $writeOptions->visibility !== null && isset($disk->getConfig()['options']['ACL'])) {
            $options['ACL'] = $writeOptions->visibility === FileVisibility::Public ? 'public-read' : 'private';
        }

        $tag = $this->signature($disk, $asset->path);

        if ($disk instanceof AwsS3V3Adapter && $tag !== null) {
            $options['Metadata'] = ['filoquent-owner' => $tag];
        }

        return $disk->put($asset->path, $stream, $options) === true;
    }

    public function attest(Assets $assets): void
    {
        $asset = $assets->default();

        if ($asset === null || $this->signingKey() === null) {
            return;
        }

        $disk = Storage::disk($asset->filesystem);

        if (! ($disk->getAdapter() instanceof LocalFilesystemAdapter)) {
            return;
        }

        $directory = dirname($asset->path);
        $marks = [];
        foreach ($assets->all() as $file) {
            throw_unless($file->filesystem === $asset->filesystem && dirname($file->path) === $directory,
                FiloquentException::class, 'Managed assets must share their write directory.');
            $identity = $this->localIdentity($disk, $file->path);
            throw_if($identity === null, FiloquentException::class, 'Unable to identify a newly stored managed asset.');
            $marks[basename($file->path)] = $this->signature($disk, $file->path."\0".$identity);
        }

        throw_unless($disk->put($directory.'/'.self::MARKER, json_encode($marks, JSON_THROW_ON_ERROR)),
            FiloquentException::class, 'Unable to record local asset ownership.');
    }

    public function exists(string $disk, string $key): bool
    {
        Asset::validatePath($key);

        return resolve(StorageAccess::class)->forReading($disk)->getDriver()->fileExists($key);
    }

    public function proof(string $name, string $key): ?string
    {
        Asset::validatePath($key);
        $disk = resolve(StorageAccess::class)->forDeletion($name);

        if ($disk instanceof AwsS3V3Adapter) {
            $head = $this->head($disk, $key);
            $tag = $head['Metadata']['filoquent-owner'] ?? null;
            $expected = $this->signature($disk, $key);
            $etag = $head['ETag'] ?? null;
            $version = $head['VersionId'] ?? null;

            return $expected !== null && is_string($tag) && hash_equals($expected, $tag) && is_string($etag)
                ? json_encode(['etag' => $etag, 'version' => is_string($version) && $version !== 'null' ? $version : null], JSON_THROW_ON_ERROR)
                : null;
        }

        if (! ($disk->getAdapter() instanceof LocalFilesystemAdapter)) {
            return null;
        }

        $marker = dirname($key).'/'.self::MARKER;
        $identity = $this->localIdentity($disk, $key);

        if ($identity === null || $this->localIdentity($disk, $marker) === null) {
            return null;
        }

        $marks = json_decode($disk->getDriver()->read($marker), true, flags: JSON_THROW_ON_ERROR);
        $expected = $this->signature($disk, $key."\0".$identity);
        $tag = $marks[basename($key)] ?? null;

        return is_string($tag) && $expected !== null && hash_equals($expected, $tag) ? $identity : null;
    }

    public function delete(string $name, string $key, string $proof): ManagedRemoval
    {
        Asset::validatePath($key);
        $disk = resolve(StorageAccess::class)->forDeletion($name);

        if ($disk instanceof AwsS3V3Adapter) {
            $identity = json_decode($proof, true, flags: JSON_THROW_ON_ERROR);
            $etag = $identity['etag'] ?? null;
            $version = $identity['version'] ?? null;
            throw_unless(is_string($etag) && ($version === null || is_string($version)), FiloquentException::class, 'Invalid S3 deletion identity.');

            if ($version === null) {
                if (! config('filoquent.maintenance.allow_unversioned_s3_deletion', false)) {
                    return ManagedRemoval::Unverified;
                }

                if (! $this->supportsConditionalDelete($disk->getClient())) {
                    return ManagedRemoval::Unverified;
                }
            }

            $observed = $this->head($disk, $key, $version);

            if ($observed === null) {
                return ManagedRemoval::Absent;
            }
            $expected = $this->signature($disk, $key);
            $tag = $observed['Metadata']['filoquent-owner'] ?? null;

            if ($expected === null || ! is_string($tag) || ! hash_equals($expected, $tag) || ($observed['ETag'] ?? null) !== $etag
                || ($version !== null && ($observed['VersionId'] ?? null) !== $version)) {
                return ManagedRemoval::Unverified;
            }

            self::s3($disk, 'deleteObject', ['Key' => $disk->path($key)] + ($version === null ? ['IfMatch' => $etag] : ['VersionId' => $version]));

            return $this->head($disk, $key, $version) === null ? ManagedRemoval::Deleted : ManagedRemoval::Unverified;
        }

        if (! ($disk->getAdapter() instanceof LocalFilesystemAdapter)) {
            return ManagedRemoval::Unverified;
        }

        if ($this->localIdentity($disk, $key) === null) {
            return $disk->getDriver()->fileExists($key) ? ManagedRemoval::Unverified : ManagedRemoval::Absent;
        }

        if ($this->proof($name, $key) !== $proof) {
            return ManagedRemoval::Unverified;
        }

        $disk->getDriver()->delete($key);

        if ($disk->getDriver()->fileExists($key)) {
            return ManagedRemoval::Unverified;
        }

        try {
            $this->cleanProof($disk, dirname($key));
        } catch (Throwable) {
            Log::warning('Filoquent could not clean up local ownership metadata.');
        }

        return ManagedRemoval::Deleted;
    }

    private function supportsConditionalDelete(object $client): bool
    {
        $api = is_callable([$client, 'getApi']) ? $client->getApi() : null;
        $operation = is_object($api) && is_callable([$api, 'getOperation']) ? $api->getOperation('DeleteObject') : null;
        $input = is_object($operation) && is_callable([$operation, 'getInput']) ? $operation->getInput() : null;

        return is_object($input) && is_callable([$input, 'hasMember']) && $input->hasMember('IfMatch') === true;
    }

    private function cleanProof(FilesystemAdapter $disk, string $directory): void
    {
        $marker = $directory.'/'.self::MARKER;

        if ($this->localIdentity($disk, $marker) === null) {
            return;
        }

        $names = json_decode($disk->getDriver()->read($marker), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($names) || $names === []) {
            return;
        }

        foreach (array_keys($names) as $name) {
            if (! is_string($name) || basename($name) !== $name || $disk->getDriver()->fileExists($directory.'/'.$name)) {
                return;
            }
        }

        $disk->getDriver()->delete($marker);
        // Removing an empty directory cannot remove any unrelated file in it.
        @rmdir($disk->path($directory));
    }

    /**
     * @return array<string, mixed>|null
     *
     * @phpstan-impure
     */
    private function head(AwsS3V3Adapter $disk, string $key, ?string $version = null): ?array
    {
        try {
            return self::s3($disk, 'headObject', ['Key' => $disk->path($key)] + ($version === null ? [] : ['VersionId' => $version]));
        } catch (Throwable $failure) {
            if (is_callable([$failure, 'getStatusCode']) && $failure->getStatusCode() === 404) {
                self::s3($disk, 'headBucket', []);

                return null;
            }

            throw $failure;
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public static function s3(AwsS3V3Adapter $disk, string $operation, array $parameters): array
    {
        $client = call_user_func([$disk, 'getClient']);
        $bucket = $disk->getConfig()['bucket'] ?? null;
        throw_unless(is_string($bucket) && is_callable([$client, $operation]),
            FiloquentException::class, 'This S3 disk does not support managed maintenance.');
        $result = $client->{$operation}(['Bucket' => $bucket] + $parameters);
        throw_unless(is_object($result) && is_callable([$result, 'toArray']), FiloquentException::class, 'Invalid S3 response.');

        return $result->toArray();
    }

    private function signingKey(): ?string
    {
        $key = config('filoquent.maintenance.signing_key') ?? config('app.key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function signature(FilesystemAdapter $disk, string $key): ?string
    {
        $secret = $this->signingKey();
        $configuration = $disk->getConfig();
        $scope = array_intersect_key($configuration, array_flip(['driver', 'root', 'prefix', 'bucket', 'endpoint', 'region']));
        ksort($scope);

        return $secret === null ? null : hash_hmac('sha256', json_encode($scope, JSON_THROW_ON_ERROR)."\0".$key, $secret);
    }

    private function localIdentity(FilesystemAdapter $disk, string $key): ?string
    {
        $path = $disk->path($key);
        clearstatcache(true, $path);
        $actual = realpath($path);

        if ($actual === false) {
            return null;
        }

        $normalize = static fn (string $value): string => DIRECTORY_SEPARATOR === '\\' ? strtolower(str_replace('\\', '/', $value)) : $value;
        $root = realpath($disk->path(''));
        throw_unless($root !== false && $normalize($actual) === $normalize($root.'/'.$key) && ! is_link($path) && is_file($path),
            FiloquentException::class, 'A managed path must resolve to the same regular file.');

        $state = lstat($path);
        throw_if($state === false, FiloquentException::class, 'Unable to identify a managed file.');

        return implode(':', [$state['dev'], $state['ino'], $state['mode'], $state['size'], $state['mtime'], $state['ctime']]);
    }
}
