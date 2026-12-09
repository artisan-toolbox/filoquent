<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Tests\Fixtures\GcDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    config(['filoquent.filesystem' => 'local', 'filoquent.maintenance.models' => [GcDocument::class]]);
    Artisan::call('migrate');
    Schema::create('gc_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
        $table->softDeletes();
    });
});

it('reports a directory occupying the exact former file path as a missing asset', function (): void {
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $path = $owner->getAttribute('attachment')->default()->path;
    $disk = Storage::disk('local');
    $disk->delete($path);
    $disk->makeDirectory($path);

    expect(Artisan::call('filoquent:health', ['--apply' => true]))->toBe(1)
        ->and(DB::table('filoquent_assetless')->pluck('path')->all())->toBe([$path])
        ->and($disk->directoryExists($path))->toBeTrue();
});

it('leaves an inaccessible root and its owner manifest unchanged during an applied health check', function (): void {
    $root = storage_path('framework/testing/absent-health-'.bin2hex(random_bytes(8)));
    $config = ['driver' => 'local', 'root' => $root];
    config(['filesystems.disks.health_missing' => $config]);
    $files = json_encode(['original' => ['filesystem' => 'health_missing', 'path' => 'assets/file.txt', 'default' => true]], JSON_THROW_ON_ERROR);
    DB::table('gc_documents')->insert(['attachment' => $files]);
    $original = DB::table('gc_documents')->value('attachment');

    expect(Artisan::call('filoquent:health', ['--apply' => true]))->toBe(1)
        ->and(is_dir($root))->toBeFalse()
        ->and(config('filesystems.disks.health_missing'))->toBe($config)
        ->and(DB::table('gc_documents')->value('attachment'))->toBe($original)
        ->and(DB::table('filoquent_assetless')->count())->toBe(0);
});
