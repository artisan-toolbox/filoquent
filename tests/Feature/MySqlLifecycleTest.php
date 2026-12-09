<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Tests\Fixtures\GcDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

it('preserves the full quarantine grace period across MySQL session time zones', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires the MySQL database lane.');
    }

    Storage::fake('timezone-test');
    config([
        'filoquent.filesystem' => 'timezone-test',
        'filoquent.maintenance.models' => [GcDocument::class],
        'filoquent.maintenance.signing_key' => 'timezone-fixture',
    ]);
    Artisan::call('migrate');
    Schema::create('gc_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
        $table->softDeletes();
    });

    DB::statement("SET time_zone = '+09:00'");
    $start = CarbonImmutable::parse('2026-01-01T23:45:00Z');
    $this->travelTo($start);
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $path = $owner->getAttribute('attachment')->default()->path;
    $owner->forceDelete();
    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0);

    DB::statement("SET time_zone = '-08:00'");
    expect(DB::table('filoquent_quarantine')->value('first_absent_at'))->toBe('2026-01-01 23:45:00');
    for ($day = 1; $day <= 30; $day++) {
        $this->travelTo($start->addDays($day)->subSecond());
        expect(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0);
    }

    expect(Artisan::call('filoquent:prune', ['--apply' => true]))->toBe(0);
    Storage::disk('timezone-test')->assertExists($path);
    $this->travelTo($start->addDays(30));
    expect(Artisan::call('filoquent:prune', ['--apply' => true]))->toBe(0);
    Storage::disk('timezone-test')->assertMissing($path);
});
