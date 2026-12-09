<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Enums\FileVisibility;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;

/** @internal */
final readonly class FileWriteOptions
{
    public function __construct(
        public ?FileVisibility $visibility = null,
        public ?string $cacheControl = null,
        public ?string $contentDisposition = null,
    ) {
        foreach ([$cacheControl, $contentDisposition] as $header) {
            throw_if($header !== null && (trim($header) === '' || preg_match('/[\x00-\x1f\x7f]/', $header) || ! mb_check_encoding($header, 'UTF-8')),
                FiloquentException::class, 'File response headers must be nonempty UTF-8 text without control characters.');
        }
    }

    /** @return array{visibility?: string, CacheControl?: string, ContentDisposition?: string} */
    public function toArray(): array
    {
        return array_filter([
            'visibility' => $this->visibility?->value,
            'CacheControl' => $this->cacheControl,
            'ContentDisposition' => $this->contentDisposition,
        ], static fn (?string $option): bool => $option !== null);
    }

    public static function fromArray(mixed $options): self
    {
        throw_unless(is_array($options), FiloquentException::class, 'Invalid managed file write options.');
        foreach ($options as $key => $value) {
            throw_unless(in_array($key, ['visibility', 'CacheControl', 'ContentDisposition'], true) && is_string($value),
                FiloquentException::class, 'Invalid managed file write options.');
        }

        $visibility = isset($options['visibility']) ? (FileVisibility::tryFrom($options['visibility'])
            ?? throw new FiloquentException('The serialized file visibility is not supported.')) : null;

        return new self($visibility, $options['CacheControl'] ?? null, $options['ContentDisposition'] ?? null);
    }
}
