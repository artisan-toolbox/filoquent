<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/** @internal */
final class FindingSearch
{
    public const string REVIEWED = 'CASE WHEN acknowledged_at IS NULL THEN 0 ELSE 1 END';

    public const string MYSQL_FILENAME = 'dashboard_filename_key';

    public const string MYSQL_PATH = 'dashboard_path_key';

    public static function apply(Connection $connection, Builder $query, string $search): void
    {
        $fullPath = str_contains($search, '/');
        $key = self::indexExpression($connection, $fullPath);
        $field = self::field($connection, $fullPath);

        // Hashes bound index size on engines with key length limits. Confirm the full, case-sensitive value.
        $predicate = match ($connection->getDriverName()) {
            'mysql' => "$key = UNHEX(SHA2(?, 256)) AND CAST($field AS BINARY) = CAST(? AS BINARY)",
            'pgsql' => "$key = md5(?::text) AND $field COLLATE \"C\" = ?",
            default => "$key = ?",
        };
        $query->whereRaw($predicate, $connection->getDriverName() === 'sqlite' ? [$search] : [$search, $search]);
    }

    /** @return literal-string */
    public static function indexExpression(Connection $connection, bool $fullPath): string
    {
        $field = self::field($connection, $fullPath);

        return match ($connection->getDriverName()) {
            'mysql' => $fullPath ? self::MYSQL_PATH : self::MYSQL_FILENAME,
            'pgsql' => "md5($field::text)",
            'sqlite' => "$field COLLATE BINARY",
            default => abort(422, 'Finding search requires MySQL, PostgreSQL, or SQLite.'),
        };
    }

    /** @return literal-string */
    public static function mysqlValue(bool $fullPath): string
    {
        $field = $fullPath ? 'path' : "SUBSTRING_INDEX(path, '/', -1)";

        return "UNHEX(SHA2($field, 256))";
    }

    /** @return literal-string */
    private static function field(Connection $connection, bool $fullPath): string
    {
        if ($fullPath) {
            return 'path';
        }

        return match ($connection->getDriverName()) {
            'mysql' => "SUBSTRING_INDEX(path, '/', -1)",
            'pgsql' => "reverse(split_part(reverse(path), '/', 1))",
            // Quote the path before turning its segments into a JSON array so filenames keep their literal characters.
            'sqlite' => <<<'SQL'
                json_extract('[' || replace(json_quote(path), '/', '","') || ']', '$[#-1]')
                SQL,
            default => abort(422, 'Finding search requires MySQL, PostgreSQL, or SQLite.'),
        };
    }
}
