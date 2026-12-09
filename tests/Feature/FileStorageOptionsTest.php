<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Attributes\File;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use ArtisanToolbox\Filoquent\Enums\FileVisibility;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Middleware;
use ArtisanToolbox\Filoquent\Upload;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter;

/** @property-read Assets|null $attachment */
#[Table('file_storage_documents')]
#[File('attachment', disk: 'restricted', visibility: FileVisibility::Private)]
class FileStorageDocument extends Model
{
    use HasFiloquent;

    public $timestamps = false;
}

#[Table('file_storage_documents')]
#[File('attachment', disk: 'local')]
class RenamedFileStorageDocument extends FileStorageDocument {}

class FileStorageVariants extends Middleware
{
    public function handle(Upload $file): array
    {
        return [
            $file->asset(),
            $file->asset('preview', name: 'preview', default: false),
            $file->asset('thumbnail', name: 'thumbnail', default: false),
        ];
    }
}

beforeEach(function (): void {
    Storage::fake('local', ['visibility' => 'private']);
    Storage::fake('restricted', ['visibility' => 'public']);
    config([
        'filoquent.filesystem' => 'local',
        'filoquent.maintenance.models' => [FileStorageDocument::class],
        'filoquent.maintenance.signing_key' => 'file-storage-options-test-key',
    ]);
    Artisan::call('migrate');
    Schema::create('file_storage_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
    });
});

it('writes to the declared disk and finds that disk during orphan collection', function (): void {
    $document = new FileStorageDocument;
    $document->setAttribute('attachment', __FILE__);
    $document->save();

    $asset = $document->fresh()->attachment->default();
    expect($asset->filesystem)->toBe('restricted')
        ->and(Storage::disk('restricted')->get($asset->path))->toBe(file_get_contents(__FILE__));
    Storage::disk('local')->assertMissing($asset->path);

    if (DIRECTORY_SEPARATOR !== '\\') {
        expect(Storage::disk('restricted')->getVisibility($asset->path))->toBe('private');
    }

    expect(Artisan::call('filoquent:status', ['--routes' => true]))->toBe(0)
        ->and(Artisan::output())->toContain(FileStorageDocument::class.'::attachment restricted assets/');
    $document->delete();
    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->pluck('path')->all())->toBe([$asset->path]);
});

it('lets an explicit cast override the PHP attribute for new writes', function (): void {
    $document = new FileStorageDocument;
    $document->mergeCasts(['attachment' => AsFile::using(visibility: FileVisibility::Public)]);
    $document->setAttribute('attachment', __FILE__);
    $document->save();

    $asset = $document->fresh()->attachment->default();
    expect($asset->filesystem)->toBe('local');
    Storage::disk('restricted')->assertMissing($asset->path);

    if (DIRECTORY_SEPARATOR !== '\\') {
        expect(Storage::disk('local')->getVisibility($asset->path))->toBe('public');
    }
});

it('uses the declared source and destination disks when previewing an owner rename', function (): void {
    expect(Artisan::call('filoquent:make-owner-rename', [
        'from-model' => FileStorageDocument::class,
        'from-column' => 'attachment',
        'to-model' => RenamedFileStorageDocument::class,
        'to-column' => 'attachment',
    ]))->toBe(0)
        ->and(Artisan::output())->toContain('Original prefix: restricted / assets/', 'Current prefix: local / assets/');
});

it('uses the original disk and write settings when regenerating variants', function (): void {
    $document = new FileStorageDocument;
    $document->setAttribute('attachment', __FILE__);
    $document->save();
    $original = $document->fresh()->attachment->default();

    $document = $document->fresh();
    $document->mergeCasts(['attachment' => AsFile::using(middleware: FileStorageVariants::class, disk: 'local', visibility: FileVisibility::Public)]);
    $asset = $document->attachment->regenerateMissing(['preview'])->get('preview');

    expect($asset->filesystem)->toBe('restricted')
        ->and($asset->path)->toStartWith(dirname($original->path).'/variants/')
        ->and(Storage::disk('restricted')->get($asset->path))->toBe(file_get_contents(__FILE__));

    if (DIRECTORY_SEPARATOR !== '\\') {
        expect(Storage::disk('restricted')->getVisibility($asset->path))->toBe('private');
    }
});

it('writes and regenerates S3 assets with the original headers, visibility, and ownership marker', function (): void {
    $disk = Mockery::mock(AwsS3V3Adapter::class);
    $disk->shouldReceive('getConfig')->andReturn(['driver' => 's3', 'bucket' => 'fixture', 'options' => ['ACL' => 'public-read']]);
    $disk->shouldReceive('getAdapter')->andReturn(Mockery::mock(FilesystemAdapter::class));
    $disk->shouldReceive('exists')->times(3)->andReturnFalse();
    $disk->shouldReceive('readStream')->twice()->andReturnUsing(fn () => fopen(__FILE__, 'rb'));
    $disk->shouldReceive('put')->times(3)->withArgs(function (string $path, mixed $stream, array $options): bool {
        expect(is_resource($stream))->toBeTrue()
            ->and($options)->toMatchArray([
                'visibility' => 'private',
                'ACL' => 'private',
                'CacheControl' => 'private, max-age=3600',
                'ContentDisposition' => 'attachment; filename="Download, report.pdf"',
            ])->and($options['Metadata']['filoquent-owner'])->toMatch('/\A[0-9a-f]{64}\z/');

        return true;
    })->andReturnTrue();
    Storage::set('archive', $disk);

    $document = new FileStorageDocument;
    $document->mergeCasts(['attachment' => AsFile::using(
        disk: 'archive',
        visibility: FileVisibility::Private,
        cacheControl: 'private, max-age=3600',
        contentDisposition: 'attachment; filename="Download, report.pdf"',
    )]);
    $document->setAttribute('attachment', __FILE__);
    $document->save();

    foreach (['preview', 'thumbnail'] as $variant) {
        $document = $document->fresh();
        $document->mergeCasts(['attachment' => AsFile::using(middleware: FileStorageVariants::class, disk: 'local')]);
        expect($document->attachment->regenerateMissing([$variant])->get($variant)?->filesystem)->toBe('archive');
    }
    expect($document->fresh()->attachment->all())->toHaveCount(3);
});

it('rejects S3 headers on a local disk before saving files or an owner', function (): void {
    $document = new FileStorageDocument;
    $document->mergeCasts(['attachment' => AsFile::using(cacheControl: 'no-store')]);
    $document->setAttribute('attachment', __FILE__);

    expect(fn () => $document->save())->toThrow(FiloquentException::class, 'A native S3 disk is required')
        ->and(FileStorageDocument::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
});

it('rejects invalid header values before assigning a file', function (string $header): void {
    expect(fn () => AsFile::using(contentDisposition: $header))->toThrow(FiloquentException::class, 'nonempty UTF-8 text');
})->with(['blank' => ' ', 'control characters' => "inline\r\n", 'invalid UTF-8' => "inline\xff"]);
