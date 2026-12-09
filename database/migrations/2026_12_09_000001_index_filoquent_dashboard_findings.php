<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Management\FindingSearch;
use ArtisanToolbox\Filoquent\Support\ManagedIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();

        if (! ManagedIndex::supports($connection)) {
            return;
        }

        foreach (['filoquent_quarantine', 'filoquent_assetless'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $connection): void {
                $order = 'id';
                $mysql = $connection->getDriverName() === 'mysql';

                if ($mysql) {
                    $blueprint->binary(FindingSearch::MYSQL_FILENAME, 32, true)->virtualAs(FindingSearch::mysqlValue(false));
                    $blueprint->binary(FindingSearch::MYSQL_PATH, 32, true)->virtualAs(FindingSearch::mysqlValue(true));
                }

                if ($table === 'filoquent_assetless') {
                    $order = '('.FindingSearch::REVIEWED.'), id';
                    $blueprint->rawIndex($order, $table.'_reviewed');
                }
                $searchOrder = $table === 'filoquent_assetless' ? '('.FindingSearch::REVIEWED.'), disk, id' : 'disk, id';
                $filename = FindingSearch::indexExpression($connection, false);
                $path = FindingSearch::indexExpression($connection, true);
                $blueprint->rawIndex(($mysql ? $filename : '('.$filename.')').', '.$searchOrder, $table.'_filename');
                $blueprint->rawIndex(($mysql ? $path : '('.$path.')').', '.$searchOrder, $table.'_path');
                $blueprint->rawIndex('disk, '.$order, $table.'_disk');
            });
        }
    }

    public function down(): void
    {
        $connection = Schema::getConnection();

        if (! ManagedIndex::supports($connection)) {
            return;
        }

        foreach (['filoquent_quarantine', 'filoquent_assetless'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $connection): void {
                if ($table === 'filoquent_assetless') {
                    $blueprint->dropIndex($table.'_reviewed');
                }
                $blueprint->dropIndex($table.'_disk');
                $blueprint->dropIndex($table.'_path');
                $blueprint->dropIndex($table.'_filename');

                if ($connection->getDriverName() === 'mysql') {
                    $blueprint->dropColumn([FindingSearch::MYSQL_FILENAME, FindingSearch::MYSQL_PATH]);
                }
            });
        }
    }
};
