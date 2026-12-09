<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\PhysicalOwner;
use Illuminate\Support\Facades\DB;

it('rejects an unqualified owner when SQLite resolves it in an attached or temporary schema', function (): void {
    config(['database.connections.owner_routes' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'tenant_']]);
    $writer = DB::connection('owner_routes');
    $writer->statement("ATTACH DATABASE ':memory:' AS tenant");
    $writer->statement('CREATE TABLE tenant.tenant_Documents (id INTEGER PRIMARY KEY)');
    $routes = new PhysicalOwner($writer);
    expect(fn () => $routes->canonical('Documents'))->toThrow(FiloquentException::class)
        ->and($routes->canonical('tenant.Documents'))->toBe('tenant.documents')
        ->and(fn () => $routes->canonical('absent.Documents'))->toThrow(FiloquentException::class);

    $writer->statement('CREATE TABLE main.tenant_Documents (id INTEGER PRIMARY KEY)');
    expect($routes->canonical('Documents'))->toBe('documents');

    $writer->statement('CREATE TEMP TABLE tenant_Documents (id INTEGER PRIMARY KEY)');
    expect(fn () => $routes->canonical('Documents'))->toThrow(FiloquentException::class);
});

it('excludes maintenance and migration tables as owner routes', function (string $table): void {
    expect(fn () => (new PhysicalOwner(DB::connection()))->canonical($table))->toThrow(FiloquentException::class);
})->with(['filoquent_quarantine', 'filoquent_assetless', 'migrations']);
