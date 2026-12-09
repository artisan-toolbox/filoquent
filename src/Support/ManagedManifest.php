<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Asset;
use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Support\Str;

/** @internal */
final readonly class ManagedManifest
{
    public function __construct(
        public string $root,
        public string $upload,
        public string $disk,
        public FileWriteOptions $writeOptions = new FileWriteOptions,
    ) {
        Asset::validatePath($root);
        throw_unless(preg_match('~(?:^|/)[0-9a-f]{40}$~D', $root) === 1 && $disk !== ''
            && (Str::isUuid($upload, 4) || Str::isUuid($upload, 7))
            && strtolower($upload) === $upload, FiloquentException::class, 'Invalid managed upload identity.');
    }

    public function directory(): string
    {
        return $this->root.'/'.$this->upload;
    }

    public function encode(Assets $assets): string
    {
        $entries = [];
        foreach ($assets->all() as $key => $asset) {
            $prefix = $this->directory().'/';
            throw_unless($asset->filesystem === $this->disk && str_starts_with($asset->path, $prefix), FiloquentException::class, 'An asset must belong to its upload directory.');
            $relative = substr($asset->path, strlen($prefix));
            self::validateRelative($relative);
            $entries[$key] = ['relative' => $relative, 'default' => $asset->default];
        }

        $manifest = ['format' => 2, 'upload' => $this->upload, 'root' => $this->root, 'disk' => $this->disk, 'assets' => $entries];
        $options = $this->writeOptions->toArray();

        if ($options !== []) {
            $manifest['write_options'] = $options;
        }

        return json_encode($manifest, JSON_THROW_ON_ERROR);
    }

    /** @param array<array-key, mixed> $value */
    public static function decode(array $value): Assets
    {
        throw_unless(($value['format'] ?? null) === 2 && is_string($value['root'] ?? null)
            && is_string($value['upload'] ?? null) && is_string($value['disk'] ?? null)
            && is_array($value['assets'] ?? null), FiloquentException::class, 'Invalid managed manifest.');

        $manifest = new self($value['root'], $value['upload'], $value['disk']);
        $assets = [];
        foreach ($value['assets'] as $key => $entry) {
            throw_unless(is_string($key) && is_array($entry) && count($entry) === 2
                && is_string($entry['relative'] ?? null) && is_bool($entry['default'] ?? null), FiloquentException::class, 'Invalid managed asset.');
            self::validateRelative($entry['relative']);
            $assets[$key] = new Asset($manifest->disk, $manifest->directory().'/'.$entry['relative'], $entry['default']);
        }

        throw_if($assets === [], FiloquentException::class, 'A stored Filoquent manifest must be a nonempty object.');

        return new Assets($assets);
    }

    public static function fromAssets(Assets $assets, FileWriteOptions $writeOptions = new FileWriteOptions): self
    {
        $asset = $assets->default();
        throw_if($asset === null, FiloquentException::class, 'A managed upload requires a default asset.');
        $matches = [];
        throw_unless(preg_match('~^(.*(?:^|/)[0-9a-f]{40})/([0-9a-f-]{36})/[^/]+$~D', $asset->path, $matches) === 1,
            FiloquentException::class, 'The existing upload directory cannot be verified.');

        return new self($matches[1], $matches[2], $asset->filesystem, $writeOptions);
    }

    public static function writeOptionsFrom(mixed $raw): FileWriteOptions
    {
        $manifest = is_string($raw) ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : null;

        return ($manifest['format'] ?? null) === 2 && array_key_exists('write_options', $manifest)
            ? FileWriteOptions::fromArray($manifest['write_options'])
            : new FileWriteOptions;
    }

    public static function idFromKey(string $prefix, string $key): ?string
    {
        if (! str_starts_with($key, $prefix.'/') || str_ends_with($key, '/.filoquent-owned')) {
            return null;
        }

        $parts = explode('/', substr($key, strlen($prefix) + 1), 2);

        if (count($parts) !== 2 || ! Str::isUuid($parts[0], 4) || strtolower($parts[0]) !== $parts[0]) {
            return null;
        }

        try {
            self::validateRelative($parts[1]);
        } catch (FiloquentException) {
            return null;
        }

        return $parts[0];
    }

    private static function validateRelative(string $relative): void
    {
        Asset::validatePath($relative);
        $parts = explode('/', $relative);

        if (count($parts) === 1) {
            return;
        }

        throw_unless(count($parts) === 3 && $parts[0] === 'variants'
            && (Str::isUuid($parts[1], 4) || Str::isUuid($parts[1], 7)) && strtolower($parts[1]) === $parts[1],
            FiloquentException::class, 'Invalid managed asset path.');
    }
}
