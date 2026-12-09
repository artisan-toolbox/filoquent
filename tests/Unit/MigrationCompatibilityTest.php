<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

it('rolls dashboard indexes back independently of the maintenance findings', function (): void {
    expect(Artisan::call('migrate'))->toBe(0);
    $tables = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->filter(fn (string $name): bool => str_starts_with($name, 'filoquent_'))
        ->sort()->values()->all();
    expect($tables)->toBe(['filoquent_assetless', 'filoquent_quarantine'])
        ->and(Schema::hasIndex('filoquent_quarantine', ['route', 'next_check_on', 'id']))->toBeTrue()
        ->and(Schema::hasIndex('filoquent_quarantine', ['route', 'last_absent_on', 'checks', 'first_absent_at', 'id']))->toBeTrue()
        ->and(Schema::hasIndex('filoquent_assetless', ['acknowledged_at', 'id']))->toBeTrue()
        ->and(Schema::hasIndex('filoquent_assetless', ['route', 'id']))->toBeTrue()
        ->and(Schema::hasIndex('filoquent_assetless', 'filoquent_assetless_filename'))->toBeTrue()
        ->and(Schema::hasIndex('filoquent_quarantine', 'filoquent_quarantine_path'))->toBeTrue()
        ->and(Artisan::call('migrate:rollback', ['--step' => 1]))->toBe(0)
        ->and(Schema::hasTable('filoquent_assetless'))->toBeTrue()
        ->and(Schema::hasIndex('filoquent_assetless', 'filoquent_assetless_filename'))->toBeFalse()
        ->and(Schema::hasIndex('filoquent_quarantine', 'filoquent_quarantine_path'))->toBeFalse()
        ->and(Artisan::call('migrate:rollback', ['--step' => 1]))->toBe(0)
        ->and(Schema::hasTable('filoquent_assetless'))->toBeFalse()
        ->and(Schema::hasTable('filoquent_quarantine'))->toBeFalse()
        ->and(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('filoquent_assetless'))->toBeTrue()
        ->and(Schema::hasTable('filoquent_quarantine'))->toBeTrue();
});
