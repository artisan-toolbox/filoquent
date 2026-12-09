<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use ArtisanToolbox\Filoquent\Support\PhysicalOwner;
use ArtisanToolbox\Filoquent\Tests\Fixtures\GcDocument;
use Illuminate\Support\Facades\DB;

pest()->group('pgsql');

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires the PostgreSQL database lane.');
    }
});

it('follows the effective PostgreSQL writer search path for each new owner route', function (): void {
    $writer = DB::connection();
    $routes = new PhysicalOwner($writer);
    $writer->statement('CREATE SCHEMA tenant_a');
    $writer->statement('CREATE SCHEMA tenant_b');
    $writer->statement('CREATE TABLE tenant_a.documents (id bigint PRIMARY KEY)');
    $writer->statement('CREATE TABLE tenant_b.documents (id bigint PRIMARY KEY)');

    $writer->statement('SET search_path TO tenant_a, tenant_b');
    expect($routes->canonical('documents'))->toBe('tenant_a.documents');
    $writer->statement('SET search_path TO tenant_b, tenant_a');
    expect($routes->canonical('documents'))->toBe('tenant_b.documents')
        ->and($routes->canonical('tenant_a.documents'))->toBe('tenant_a.documents');
});

it('resolves prefixed and truncated mixed-case owner names to the same physical PostgreSQL table', function (): void {
    $writer = DB::connection();
    $writer->setTablePrefix('x_');
    $common = 'Case'.str_repeat('a', 57);
    $writer->statement('CREATE TABLE "x_'.$common.'first_alias" (id bigint PRIMARY KEY)');

    $routes = new PhysicalOwner($writer);
    expect($routes->canonical($common.'first_alias'))->toBe('public.'.$common)
        ->and($routes->canonical('public.'.$common.'second_alias'))->toBe('public.'.$common);
});

it('refuses to certify absence when the PostgreSQL owner table has row-level security enabled', function (): void {
    config(['filoquent.maintenance.models' => [GcDocument::class]]);
    DB::statement('CREATE TABLE gc_documents (id bigint PRIMARY KEY, attachment json)');
    DB::statement('ALTER TABLE gc_documents ENABLE ROW LEVEL SECURITY');

    $scopes = (new ManagedScopes)->all();
    expect($scopes)->toHaveCount(1)
        ->and(fn () => $scopes[0]->assertReadable())->toThrow(FiloquentException::class, 'Row-level security');
});
