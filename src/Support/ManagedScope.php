<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/** @internal */
final class ManagedScope
{
    private bool $readable = false;

    private bool $indexed = false;

    public function __construct(
        public readonly Connection $connection,
        public readonly string $model,
        public readonly string $table,
        public readonly string $column,
        public readonly string $primaryKey,
        public readonly string $disk,
        public readonly string $prefix,
        public readonly string $revision,
    ) {}

    public function owners(): Builder
    {
        return $this->connection->table($this->table)->useWritePdo();
    }

    /**
     * @param  list<string>  $uuids
     * @return array<string, Assets>
     */
    public function references(array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }

        $this->assertReadable();

        if (! $this->indexed) {
            throw_unless(ManagedIndex::ready($this->connection, $this->table, $this->column),
                FiloquentException::class, 'The managed UUID index is missing or invalid.');
            $this->indexed = true;
        }
        throw_if(ManagedIndex::hasUntrusted($this->connection, $this->table, $this->column),
            FiloquentException::class, 'At least one unmanaged or malformed manifest prevents a reliable absence check.');

        $references = [];
        foreach (ManagedIndex::lookup($this->connection, $this->table, $this->column, $uuids) as $owner) {
            $id = $owner->filoquent_lookup_uuid;
            $assets = AsFile::decode($owner->filoquent_manifest);
            throw_unless($assets !== null && ! isset($references[$id]),
                FiloquentException::class, 'The managed upload locator is ambiguous.');
            $references[$id] = $assets;
        }

        return $references;
    }

    public function assertReadable(bool $fresh = false): void
    {
        if ($this->readable && ! $fresh) {
            return;
        }
        $this->indexed = false;
        $schema = $this->connection->getSchemaBuilder();
        $primary = $schema->getIndexes($this->table);
        throw_unless(array_any($primary, fn (array $index): bool => $index['primary'] && $index['columns'] === [$this->primaryKey]),
            FiloquentException::class, 'A managed owner requires a physical single-column primary key.');

        if ($this->connection->getDriverName() === 'pgsql') {
            $name = $this->connection->getQueryGrammar()->wrapTable($this->table);
            $row = $this->connection->selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = to_regclass(?)', [$name], false);
            throw_unless($row !== null && in_array($row->relrowsecurity, [false, 'f', '0', 0], true),
                FiloquentException::class, 'Row-level security prevents complete owner verification.');
        }
        $this->readable = true;
    }
}
