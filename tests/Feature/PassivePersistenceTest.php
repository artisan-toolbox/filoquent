<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use ArtisanToolbox\Filoquent\Support\PublicationGuard;
use Composer\Autoload\ClassLoader;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** @property-read Assets|null $avatar */
#[Table(name: 'passive_upload_records')]
final class PassiveUploadRecord extends Model
{
    use HasFiloquent;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['avatar' => AsFile::class];
    }
}

it('publishes the asset before saving its owner without maintenance tables', function (): void {
    config(['filoquent.filesystem' => 'local']);
    Storage::fake('local');
    Schema::create('passive_upload_records', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('avatar');
    });

    $record = new PassiveUploadRecord;
    $record->setAttribute('avatar', __FILE__);
    PassiveUploadRecord::created(function (PassiveUploadRecord $saved): void {
        expect($saved->avatar?->default()?->exists())->toBeTrue();
    });

    expect($record->save())->toBeTrue();
    $asset = $record->fresh()?->avatar?->default();
    expect($asset)->not->toBeNull();
    $parts = explode('/', $asset->path);

    expect($parts[0])->toBe('assets')
        ->and($parts[1])->toBe(hash('sha1', PassiveUploadRecord::class.'::avatar'))
        ->and(Str::isUuid($parts[2], 4))->toBeTrue()
        ->and(Schema::hasTable('filoquent_uploads'))->toBeFalse()
        ->and(Schema::hasTable('filoquent_quarantine'))->toBeFalse();

    expect($record->delete())->toBeTrue();
    Storage::disk('local')->assertExists($asset->path);
});

it('fails to save the owner if the filesystem refuses the asset', function (): void {
    config(['filoquent.filesystem' => 'local']);
    Schema::create('passive_upload_records', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('avatar');
    });
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('getAdapter')->once()->andReturn(Storage::fake('local')->getAdapter());
    $disk->shouldReceive('exists')->once()->andReturnFalse();
    $disk->shouldReceive('getConfig')->once()->andReturn([]);
    $disk->shouldReceive('put')->once()->andReturnFalse();
    $disk->shouldReceive('delete')->once()->andReturnTrue();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);

    $record = new PassiveUploadRecord;
    $record->setAttribute('avatar', __FILE__);

    expect(fn (): bool => $record->save())->toThrow(FiloquentException::class, 'Unable to write an asset');
    expect(PassiveUploadRecord::query()->count())->toBe(0)->and($record->exists)->toBeFalse();
});

it('prepares a historical manifest for the expression index without moving the file', function (): void {
    config(['filoquent.filesystem' => 'local', 'filoquent.maintenance.models' => [PassiveUploadRecord::class]]);
    Storage::fake('local');
    Schema::create('passive_upload_records', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('avatar');
    });
    $scope = resolve(ManagedScopes::class)->all()[0];
    $upload = (string) Str::uuid7();
    $path = $scope->prefix.'/'.$upload.'/avatar.txt';
    Storage::disk('local')->put($path, 'avatar');
    $manifest = json_encode(['original' => ['filesystem' => 'local', 'path' => $path, 'default' => true]], JSON_THROW_ON_ERROR);
    $id = $scope->owners()->insertGetId(['avatar' => $manifest]);
    $before = $scope->owners()->where('id', $id)->value('avatar');

    expect(Artisan::call('filoquent:prepare-index', ['scope' => $scope->revision]))->toBe(0)
        ->and($scope->owners()->where('id', $id)->value('avatar'))->toBe($before);
    expect(Artisan::call('filoquent:prepare-index', ['scope' => $scope->revision, '--apply' => true]))->toBe(0)
        ->and($scope->references([$upload])[$upload]->default()?->path)->toBe($path);
    Storage::disk('local')->assertExists($path);
});

it('discovers file declarations under a configured PSR-4 model directory', function (): void {
    Storage::fake('local');
    $path = sys_get_temp_dir().'/filoquent-discovery-'.Str::uuid();
    File::makeDirectory($path);
    File::put($path.'/DiscoveredOwner.php', <<<'MODEL'
        <?php

        namespace PassiveDiscovery;

        use ArtisanToolbox\Filoquent\Attributes\File;
        use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
        use Illuminate\Database\Eloquent\Model;

        #[File('avatar')]
        final class DiscoveredOwner extends Model
        {
            use HasFiloquent;
        }
        MODEL);
    $loader = new ClassLoader;
    $loader->addPsr4('PassiveDiscovery\\', $path);
    $loader->register();

    try {
        config(['filoquent.filesystem' => 'local', 'filoquent.maintenance.model_paths' => ['PassiveDiscovery' => $path]]);
        $scopes = resolve(ManagedScopes::class)->all();

        expect($scopes)->toHaveCount(1)
            ->and($scopes[0]->model)->toBe('PassiveDiscovery\\DiscoveredOwner')
            ->and($scopes[0]->column)->toBe('avatar')
            ->and($scopes[0]->prefix)->toBe('assets/'.hash('sha1', 'PassiveDiscovery\\DiscoveredOwner::avatar'));
    } finally {
        $loader->unregister();
        File::deleteDirectory($path);
    }
});

it('keeps the publication lock through the selected outer transaction and releases it after a callback failure', function (): void {
    $writer = DB::connection();

    if (! in_array($writer->getDriverName(), ['mysql', 'pgsql'], true)) {
        test()->markTestSkipped('Requires two native SQL writer sessions.');
    }
    config(['database.connections.passive_peer' => array_replace($writer->getConfig(), ['name' => 'passive_peer'])]);
    $peer = DB::connection('passive_peer');
    $upload = (string) Str::uuid();

    try {
        $writer->beginTransaction();
        $writer->afterCommit(static fn () => throw new RuntimeException('A previous commit callback failed.'));
        $peer->beginTransaction();
        PublicationGuard::take($writer, $upload);
        $peer->commit();
        $peer->beginTransaction();
        expect(fn () => PublicationGuard::take($peer, $upload))->toThrow(FiloquentException::class, 'busy');
        $peer->rollBack();

        expect(fn () => $writer->commit())->toThrow(RuntimeException::class, 'previous commit callback failed');
        $peer->transaction(fn () => PublicationGuard::take($peer, $upload));
    } finally {
        $writer->rollBack(0);
        $peer->rollBack(0);
        DB::purge('passive_peer');
    }
});
