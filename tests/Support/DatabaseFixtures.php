<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Tests\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DatabaseFixtures
{
    public static function seedOwners(int $population, string $table): void
    {
        DB::statement('INSERT INTO '.DB::connection()->getQueryGrammar()->wrapTable($table).' (id) SELECT n FROM '.self::population($population));

        if (DB::getDriverName() === 'pgsql') {
            DB::select("SELECT setval(pg_get_serial_sequence(?, 'id'), ?, true)", [$table, $population]);
        }
    }

    private static function population(int $population): string
    {
        throw_if($population < 1 || $population > 1_000_000, InvalidArgumentException::class, 'Fixture populations must contain between one and one million rows.');

        if (DB::getDriverName() === 'pgsql') {
            return 'generate_series(1, '.$population.') AS population(n)';
        }

        if (DB::getDriverName() === 'mysql') {
            $digits = '(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
            $terms = [];
            $joins = [];
            for ($index = 0; $index < strlen((string) ($population - 1)); $index++) {
                $terms[] = 'd'.$index.'.d * '.(10 ** $index);
                $joins[] = $digits.' d'.$index;
            }
            $number = '1 + '.implode(' + ', $terms);

            return '(SELECT '.$number.' n FROM '.implode(' CROSS JOIN ', $joins).' WHERE '.$number.' <= '.$population.') population';
        }

        return '(WITH RECURSIVE population(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM population WHERE n < '.$population.') SELECT n FROM population) population';
    }
}
