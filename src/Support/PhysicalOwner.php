<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Database\Connection;
use stdClass;
use WeakMap;

/** @internal */
final class PhysicalOwner
{
    /** @var WeakMap<Connection, array{schema: string, fold: bool}>|null */
    private static ?WeakMap $identities = null;

    /** @var WeakMap<Connection, int>|null */
    private static ?WeakMap $postgresIdentifierLimits = null;

    public function __construct(private readonly Connection $connection) {}

    public function canonical(string $table): string
    {
        $table = $this->logical($table);
        [$qualifier, $name] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($table);

        if ($qualifier !== null) {
            $this->assertSchema($qualifier);
        } else {
            $resolved = $this->resolvedSchema($name);
            throw_if($resolved !== null && $resolved !== $this->identity()['schema'], FiloquentException::class, 'The unqualified owner table resolves outside the selected default schema. Use an explicit qualified owner table name before checking its files.');
        }

        return $table;
    }

    private function logical(string $table): string
    {
        $this->validate($table);

        if ($this->connection->getDriverName() === 'pgsql') {
            [$schema, $name] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($table);
            $limit = $this->postgresIdentifierLimit();
            $prefix = $this->connection->getTablePrefix();
            throw_if(strlen($prefix) >= $limit || str_contains($prefix, '.'), FiloquentException::class, 'The PostgreSQL table prefix cannot represent a unique physical owner name.');
            $name = substr($name, 0, $limit - strlen($prefix));

            if ($schema === null) {
                $schema = $this->postgresRelation($name)->schema_name
                    ?? $this->connection->selectFromWriteConnection('select pg_catalog.current_schema() as schema_name')[0]->schema_name;
            }
            throw_unless(is_string($schema) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $schema), FiloquentException::class, 'The resolved owner schema cannot be represented in a maintenance route.');
            $route = substr($schema, 0, $limit).'.'.$name;
            $this->validate($route);

            return $route;
        }

        $identity = $this->identity();
        $table = $identity['fold'] ? strtolower($table) : $table;
        $schema = $identity['fold'] ? strtolower($identity['schema']) : $identity['schema'];
        [$qualifier, $name] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($table);

        return $qualifier === null || $qualifier === $schema ? $name : $qualifier.'.'.$name;
    }

    private function assertSchema(string $schema): void
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            $accessible = $this->connection->selectFromWriteConnection("select 1 from pg_catalog.pg_namespace where nspname = ? and pg_catalog.has_schema_privilege(oid, 'USAGE')", [$schema]);
            throw_if($accessible === [], FiloquentException::class, 'The owner schema is unavailable on the selected writer. Restore its connection before checking its files.');

            return;
        }
        $identity = $this->identity();
        foreach ($this->connection->getSchemaBuilder()->getSchemas() as $candidate) {
            if ($identity['fold'] ? strcasecmp($candidate['name'], $schema) === 0 : $candidate['name'] === $schema) {
                return;
            }
        }

        throw new FiloquentException('The owner schema is unavailable on the selected writer. Restore its connection before checking its files.');
    }

    private function postgresIdentifierLimit(): int
    {
        self::$postgresIdentifierLimits ??= new WeakMap;

        return self::$postgresIdentifierLimits[$this->connection] ??= (int) $this->connection->selectFromWriteConnection('show max_identifier_length')[0]->max_identifier_length;
    }

    /** @return (stdClass&object{schema_name: string, kind: string})|null */
    private function postgresRelation(string $table): ?stdClass
    {
        $quoted = $this->connection->getQueryGrammar()->wrapTable($table);

        return $this->connection->selectFromWriteConnection('select n.nspname as schema_name, c.relkind as kind from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace where c.oid = pg_catalog.to_regclass(?)', [$quoted])[0] ?? null;
    }

    private function resolvedSchema(string $name): ?string
    {
        $physical = $this->connection->getTablePrefix().$name;

        if ($this->connection->getDriverName() === 'sqlite') {
            if ($this->connection->selectFromWriteConnection("SELECT 1 FROM sqlite_temp_master WHERE name = ? COLLATE NOCASE AND type IN ('table', 'view') LIMIT 1", [$physical]) !== []) {
                return 'temp';
            }

            if ($this->connection->selectFromWriteConnection("SELECT 1 FROM main.sqlite_master WHERE name = ? COLLATE NOCASE AND type IN ('table', 'view') LIMIT 1", [$physical]) !== []) {
                return 'main';
            }
            foreach ($this->connection->selectFromWriteConnection('PRAGMA database_list') as $schema) {
                if (in_array($schema->name, ['main', 'temp'], true)) {
                    continue;
                }
                $quoted = '"'.str_replace('"', '""', $schema->name).'"';

                if ($this->connection->selectFromWriteConnection("SELECT 1 FROM {$quoted}.sqlite_master WHERE name = ? COLLATE NOCASE AND type IN ('table', 'view') LIMIT 1", [$physical]) !== []) {
                    throw_unless(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $schema->name), FiloquentException::class, 'The resolved owner schema cannot be represented in a maintenance route.');

                    return strtolower($schema->name);
                }
            }
        } elseif ($this->connection->getDriverName() === 'sqlsrv') {
            $quoted = '['.str_replace(']', ']]', $physical).']';
            $row = $this->connection->selectFromWriteConnection('SELECT SCHEMA_NAME(schema_id) AS schema_name FROM sys.objects WHERE object_id = OBJECT_ID(?)', [$quoted])[0] ?? null;

            if ($row !== null) {
                throw_unless(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $row->schema_name), FiloquentException::class, 'The resolved owner schema cannot be represented in a maintenance route.');

                return $this->identity()['fold'] ? strtolower($row->schema_name) : $row->schema_name;
            }
        }

        return null;
    }

    /** @return array{schema: string, fold: bool} */
    private function identity(): array
    {
        self::$identities ??= new WeakMap;

        if (isset(self::$identities[$this->connection])) {
            return self::$identities[$this->connection];
        }

        $schema = $this->connection->getSchemaBuilder()->getCurrentSchemaName();
        throw_if(! is_string($schema) || $schema === '', FiloquentException::class, 'The selected writer must declare its default owner schema.');
        $fold = match ($this->connection->getDriverName()) {
            'sqlite' => true,
            'mysql', 'mariadb' => $this->mysqlFoldsIdentifiers(),
            'sqlsrv' => $this->sqlServerFoldsIdentifiers(),
            default => throw new FiloquentException('The selected writer cannot determine owner table identifier semantics.'),
        };

        return self::$identities[$this->connection] = ['schema' => $fold ? strtolower($schema) : $schema, 'fold' => $fold];
    }

    private function mysqlFoldsIdentifiers(): bool
    {
        $row = $this->connection->selectFromWriteConnection('SELECT @@lower_case_table_names AS identifier_case')[0] ?? null;
        $value = $row->identifier_case ?? null;
        throw_unless(in_array($value, [0, 1, 2, '0', '1', '2'], true), FiloquentException::class, 'The selected writer did not report its table identifier case mode.');

        return (int) $value !== 0;
    }

    private function sqlServerFoldsIdentifiers(): bool
    {
        $row = $this->connection->selectFromWriteConnection("SELECT CONVERT(varchar(128), DATABASEPROPERTYEX(DB_NAME(), 'Collation')) AS identifier_collation")[0] ?? null;
        $collation = $row->identifier_collation ?? null;
        throw_if(! is_string($collation), FiloquentException::class, 'The selected writer did not report its database identifier collation.');

        if (preg_match('/_(?:CS|BIN|BIN2)(?:_|$)/i', $collation)) {
            return false;
        }
        throw_unless(preg_match('/_CI(?:_|$)/i', $collation), FiloquentException::class, 'The selected writer has unsupported database identifier case semantics.');

        return true;
    }

    private function validate(string $table): void
    {
        $name = $this->connection->getName();
        throw_if(! is_string($name) || $name === '' || str_contains($name, '::') || ! is_array(config('database.connections.'.$name)), FiloquentException::class, 'Choose a configured writer connection for owner maintenance.');
        throw_if(strlen($table) > 128 || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?\z/', $table), FiloquentException::class, 'Use a valid logical owner table name on the selected writer schema.');
        $migrations = config('database.migrations');
        $protected = ['filoquent_quarantine', 'filoquent_assetless', 'migrations', is_array($migrations) ? ($migrations['table'] ?? 'migrations') : $migrations];
        $segments = explode('.', $table);
        $logical = end($segments);
        $prefix = $this->connection->getTablePrefix();

        foreach ($protected as $value) {
            throw_if(strcasecmp($logical, (string) $value) === 0 || strcasecmp($logical, $prefix.$value) === 0, FiloquentException::class, 'Filoquent and migration infrastructure cannot be used as owner tables.');
        }
    }
}
