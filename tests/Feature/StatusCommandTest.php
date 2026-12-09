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
});

it('lists the configured writer and discovered owner routes without changing files or findings', function (): void {
    Artisan::call('migrate');
    Schema::create('gc_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
        $table->softDeletes();
    });
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $files = Storage::disk('local')->allFiles();
    $manifest = $owner->fresh()?->getRawOriginal('attachment');

    expect(Artisan::call('filoquent:status', ['--routes' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Accessible', 'Installed', GcDocument::class.'::attachment', 'local', DB::getDefaultConnection())
        ->and(Storage::disk('local')->allFiles())->toBe($files)
        ->and($owner->fresh()?->getRawOriginal('attachment'))->toBe($manifest)
        ->and(DB::table('filoquent_assetless')->count())->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(0);
});

it('reports absent maintenance tables without installing them', function (): void {
    expect(Artisan::call('filoquent:status'))->toBe(1)
        ->and(Artisan::output())->toContain('Run the maintenance migration', 'Accessible')
        ->and(Schema::hasTable('filoquent_quarantine'))->toBeFalse()
        ->and(Schema::hasTable('filoquent_assetless'))->toBeFalse();
});

it('reports unavailable storage without creating its missing root', function (): void {
    Artisan::call('migrate');
    $root = storage_path('framework/testing/filoquent-status-'.bin2hex(random_bytes(8)));
    config(['filoquent.filesystem' => 'missing', 'filesystems.disks.missing' => ['driver' => 'local', 'root' => $root]]);

    expect(Artisan::call('filoquent:status'))->toBe(1)
        ->and(Artisan::output())->toContain('Unavailable', 'Installed')
        ->and(is_dir($root))->toBeFalse();
});
