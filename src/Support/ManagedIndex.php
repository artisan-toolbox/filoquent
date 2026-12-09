<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use stdClass;

/** @internal */
final class ManagedIndex
{
    public static function register(): void
    {
        $addIndex = self::addIndex(...);
        $dropIndex = self::dropIndex(...);
        $mysqlLayout = self::mysqlLayout(...);

        Blueprint::macro('filoquent', function (string $column): ColumnDefinition {
            /** @var Blueprint $this */
            $definition = $this->json($column);

            if (ManagedIndex::supports($this->connection)
                && ($this->creating() || ! $this->connection->getSchemaBuilder()->hasColumn($this->getTable(), $column))) {
                $this->indexFiloquentColumn($column);
            }

            return $definition;
        });

        Blueprint::macro('indexFiloquentColumn', function (string $column) use ($addIndex, $mysqlLayout): void {
            /** @var Blueprint $this */
            $table = $this->getTable();
            $name = ManagedIndex::indexName($this->connection, $table, $column);
            $expression = '('.ManagedIndex::expression($this->connection, $column).')';
            $grammar = $this->connection->getQueryGrammar();
            $mysql = $this->connection->getDriverName() === 'mysql';

            $queued = array_any($this->getCommands(), static function (Fluent $command) use ($name, $expression, $grammar, $mysql): bool {
                $part = $command->get('columns.0');

                return $command->get('name') === 'index' && $command->get('index') === $name
                    && $command->get('columns.1') === null
                    && ($mysql ? $part === $name : $part instanceof Expression && $part->getValue($grammar) === $expression);
            });

            if ($queued) {
                return;
            }

            if ($mysql) {
                $layout = $this->creating() ? null : $mysqlLayout($this->connection, $table, $column);

                if ($layout?->indexed) {
                    return;
                }

                if ($layout?->preview) {
                    $this->dropIndex($name);
                }
                $addIndex($this, $this->connection, $column, $layout->column ?? false);
            } elseif ($this->creating() || ! ManagedIndex::ready($this->connection, $table, $column)) {
                $addIndex($this, $this->connection, $column);
            }
        });

        Blueprint::macro('dropFiloquentColumn', function (string $column) use ($dropIndex): void {
            /** @var Blueprint $this */
            $dropIndex($this, $this->connection, $column);
            $this->dropColumn($column);
        });

        Blueprint::macro('renameFiloquentColumn', function (string $from, string $to) use ($addIndex, $dropIndex): void {
            /** @var Blueprint $this */
            $dropIndex($this, $this->connection, $from);
            $this->renameColumn($from, $to);
            $addIndex($this, $this->connection, $to);
        });
    }

    private static function addIndex(Blueprint $blueprint, Connection $connection, string $column, bool $hasVirtualColumn = false): void
    {
        $name = self::indexName($connection, $blueprint->getTable(), $column);
        $expression = self::expression($connection, $column);

        if ($connection->getDriverName() === 'mysql') {
            if (! $hasVirtualColumn) {
                $blueprint->string($name, 36)->charset('ascii')->virtualAs($expression)->invisible();
            }
            $blueprint->index($name, $name);

            return;
        }

        $blueprint->rawIndex('('.$expression.')', $name);
    }

    private static function dropIndex(Blueprint $blueprint, Connection $connection, string $column): void
    {
        $table = $blueprint->getTable();
        $name = self::indexName($connection, $table, $column);

        if ($connection->getDriverName() === 'mysql') {
            $layout = self::mysqlLayout($connection, $table, $column);

            if ($layout->indexed || $layout->preview) {
                $blueprint->dropIndex($name);
            }

            if ($layout->column) {
                $blueprint->dropColumn($name);
            }
        } elseif (self::supports($connection) && self::ready($connection, $table, $column)) {
            $blueprint->dropIndex($name);
        }
    }

    public static function supports(Connection $connection): bool
    {
        return in_array($connection->getDriverName(), ['mysql', 'pgsql', 'sqlite'], true);
    }

    public static function indexName(Connection $connection, string $table, string $column): string
    {
        $physical = $connection->getTablePrefix().Str::afterLast($table, '.');

        if (in_array($connection->getDriverName(), ['sqlite', 'mysql'], true)) {
            // MySQL names indexes per table. SQLite folds identifiers in its shared namespace.
            return self::name(strtolower($physical), strtolower($column));
        }

        return self::name($physical, $column);
    }

    public static function name(string $table, string $column): string
    {
        return 'filoquent_uuid_'.substr(hash('sha256', Str::afterLast($table, '.')."\0".$column), 0, 24);
    }

    /**
     * SQL NULL is an empty attribute. The empty string identifies an unverified
     * representation that must prevent negative ownership decisions.
     */
    public static function expression(Connection $connection, string $column): string
    {
        throw_unless(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $column), FiloquentException::class, 'An indexed Filoquent column must be a simple SQL identifier.');
        $driver = $connection->getDriverName();
        $field = $connection->getQueryGrammar()->wrap($driver === 'pgsql' ? $column : strtolower($column));
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[47][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

        if ($driver === 'pgsql') {
            $body = "({$field}::jsonb)";
            $id = "({$body}->>'upload')";
            $valid = "{$body}->'format' = '2'::jsonb AND jsonb_typeof({$body}->'assets') = 'object' AND {$id} ~ '^{$uuid}$'";

            return "CASE WHEN {$field} IS NULL THEN NULL WHEN {$valid} THEN {$id} ELSE '' END";
        }

        if ($driver === 'mysql') {
            $format = "JSON_EXTRACT({$field}, '$.format')";
            $id = "JSON_UNQUOTE(JSON_EXTRACT({$field}, '$.upload'))";
            $valid = "JSON_TYPE({$format}) = 'INTEGER' AND {$format} = 2 AND JSON_TYPE(JSON_EXTRACT({$field}, '$.assets')) = 'OBJECT' AND CHAR_LENGTH({$id}) = 36 AND IS_UUID({$id}) AND HEX(LOWER({$id})) = HEX({$id}) AND SUBSTR({$id}, 15, 1) IN ('4', '7') AND SUBSTR({$id}, 20, 1) IN ('8', '9', 'a', 'b')";

            return "CAST(CASE WHEN {$field} IS NULL THEN NULL WHEN {$valid} THEN {$id} ELSE '' END AS CHAR(36) CHARACTER SET ascii)";
        }

        throw_unless($driver === 'sqlite', FiloquentException::class, 'Filoquent lookup indexes require SQLite, PostgreSQL, or MySQL.');
        $id = "json_extract({$field}, '$.upload')";
        $valid = "json_type({$field}, '$.format') = 'integer' AND json_extract({$field}, '$.format') = 2 AND json_type({$field}, '$.assets') = 'object' AND {$id} GLOB '????????-????-[47]???-[89ab]???-????????????' AND length(replace({$id}, '-', '')) = 32 AND {$id} NOT GLOB '*[^0-9a-f-]*'";

        return "CASE WHEN typeof({$field}) = 'null' THEN NULL WHEN NOT json_valid({$field}) THEN '' WHEN {$valid} THEN {$id} ELSE '' END";
    }

    public static function hasUntrusted(Connection $connection, string $table, string $column): bool
    {
        $target = $connection->getQueryGrammar()->wrapTable($table);
        $expression = self::lookupExpression($connection, $table, $column);

        return $connection->scalar("SELECT 1 FROM {$target} WHERE {$expression} = ? LIMIT 1", [''], false) !== null;
    }

    /**
     * @param  list<string>  $uuids
     * @return list<stdClass>
     */
    public static function lookup(Connection $connection, string $table, string $column, array $uuids, bool $indexed = true): array
    {
        if ($uuids === []) {
            return [];
        }

        $grammar = $connection->getQueryGrammar();
        $target = $connection->getQueryGrammar()->wrapTable($table);
        $field = $grammar->wrap($column);
        $expression = self::lookupExpression($connection, $table, $column, $indexed);
        $bindings = implode(', ', array_fill(0, count($uuids), '?'));
        // An extra match proves ambiguity without hydrating an unbounded set of duplicate owners.
        $limit = count($uuids) + 1;

        $sql = "SELECT {$expression} AS filoquent_lookup_uuid, {$field} AS filoquent_manifest FROM {$target} WHERE {$expression} IN ({$bindings}) LIMIT {$limit}";

        return array_values($connection->select($sql, $uuids, false));
    }

    private static function lookupExpression(Connection $connection, string $table, string $column, bool $indexed = true): string
    {
        return $indexed && $connection->getDriverName() === 'mysql'
            ? $connection->getQueryGrammar()->wrap(self::indexName($connection, $table, $column))
            : self::expression($connection, $column);
    }

    public static function ready(Connection $connection, string $table, string $column): bool
    {
        if ($connection->getDriverName() === 'mysql') {
            return self::mysqlLayout($connection, $table, $column)->indexed;
        }

        [$schema, $logical] = $connection->getSchemaBuilder()->parseSchemaAndTable($table);
        $physical = $connection->getTablePrefix().$logical;
        $name = self::indexName($connection, $table, $column);
        $grammar = $connection->getQueryGrammar();
        $target = $grammar->wrapTable($table);
        $expression = self::expression($connection, $column);

        if ($connection->getDriverName() === 'sqlite') {
            $catalog = $grammar->wrap($schema ?? 'main').'.sqlite_schema';
            $row = $connection->selectOne("SELECT sql FROM {$catalog} WHERE type = 'index' AND tbl_name = ? COLLATE NOCASE AND name = ?", [$physical, $name], false);

            return isset($row->sql) && is_string($row->sql) && str_ends_with($row->sql, '(('.$expression.'))');
        }

        $row = $connection->selectOne('SELECT pg_get_expr(i.indexprs, i.indrelid) AS expr FROM pg_catalog.pg_index AS i JOIN pg_catalog.pg_class AS c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(?) AND c.relname = ? AND i.indpred IS NULL AND i.indisvalid AND i.indisready AND i.indnkeyatts = 1', [$target, $name], false);

        return self::matchesExpression($row->expr ?? null, $expression);
    }

    /** @return object{column: bool, indexed: bool, preview: bool} */
    private static function mysqlLayout(Connection $connection, string $table, string $column): object
    {
        [$schema, $logical] = $connection->getSchemaBuilder()->parseSchemaAndTable($table);
        $name = self::indexName($connection, $table, $column);
        $expression = self::expression($connection, $column);
        $layout = $connection->selectOne(<<<'SQL'
            SELECT c.generation_expression AS generated_expression, s.column_name AS indexed_column, s.expression AS functional_expression
            FROM information_schema.tables AS t
            LEFT JOIN information_schema.columns AS c
                ON c.table_schema = t.table_schema AND c.table_name = t.table_name AND c.column_name = ?
                AND c.column_type = 'varchar(36)' AND c.character_set_name = 'ascii'
                AND c.extra LIKE '%VIRTUAL GENERATED%' AND c.extra LIKE '%INVISIBLE%'
            LEFT JOIN information_schema.statistics AS s
                ON s.table_schema = t.table_schema AND s.table_name = t.table_name AND s.index_name = ?
                AND s.seq_in_index = 1 AND s.is_visible = 'YES' AND s.sub_part IS NULL AND s.index_type = 'BTREE'
                AND NOT EXISTS (
                    SELECT 1 FROM information_schema.statistics AS part
                    WHERE part.table_schema = s.table_schema AND part.table_name = s.table_name
                    AND part.index_name = s.index_name AND part.seq_in_index = 2
                )
            WHERE t.table_schema = COALESCE(?, DATABASE()) AND t.table_name = ?
            SQL, [$name, $name, $schema, $connection->getTablePrefix().$logical], false);
        $generated = self::matchesExpression($layout->generated_expression ?? null, $expression);

        return (object) [
            'column' => $generated,
            'indexed' => $generated && ($layout->indexed_column ?? null) === $name,
            'preview' => self::matchesExpression($layout->functional_expression ?? null, $expression),
        ];
    }

    private static function matchesExpression(mixed $actual, string $expected): bool
    {
        // Native catalogs deparse grouping, implicit string casts and charset introducers.
        return is_string($actual) && self::normalized($actual) === self::normalized($expected);
    }

    private static function normalized(string $expression): string
    {
        $value = str_replace("\'", "'", $expression);
        $parts = preg_split("/('(?:''|[^'])*')/", $value, flags: PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return '';
        }
        foreach ($parts as $key => $part) {
            if ($key % 2 === 1) {
                continue;
            }
            $sql = strtolower($part);
            $sql = str_replace(['::text', '::jsonb', 'charset'], ['', '', 'character set'], $sql);
            $sql = preg_replace('/_(?:utf8mb[34]|ascii)$/', '', $sql) ?? $sql;
            $parts[$key] = preg_replace('/[\s()"`]+/', '', $sql) ?? $sql;
        }

        return implode('', $parts);
    }
}
