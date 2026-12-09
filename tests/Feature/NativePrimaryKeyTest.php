<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** @property-write string $attachment */
#[Unguarded]
#[WithoutIncrementing]
class NativeUuidDocument extends Model
{
    use HasFiloquent;

    public $timestamps = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['attachment' => AsFile::class];
    }
}

it('uses the persisted native UUID spelling when an owner replaces its file', function (): void {
    Storage::fake('local');
    config(['filoquent.filesystem' => 'local']);
    Schema::create('native_uuid_documents', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->filoquent('attachment')->nullable();
    });
    $assigned = 'A44EFD5E-17CD-4CE6-AD4C-A2A41B2C3D4E';
    $expected = DB::getDriverName() === 'pgsql' ? strtolower($assigned) : $assigned;
    $document = NativeUuidDocument::query()->create(['id' => $assigned, 'attachment' => __FILE__]);
    $asset = $document->getAttribute('attachment')->default();

    expect(DB::table('native_uuid_documents')->value('id'))->toBe($expected)
        ->and($document->getRawOriginal('id'))->toBe($expected)
        ->and($asset->exists())->toBeTrue();

    $fresh = NativeUuidDocument::query()->whereKey($expected)->firstOrFail();
    $fresh->attachment = __FILE__;
    $fresh->save();
    $replacement = $fresh->getAttribute('attachment')->default();
    expect($replacement->path)->not->toBe($asset->path)
        ->and($fresh->fresh()->getAttribute('attachment')->default()->path)->toBe($replacement->path);
    $fresh->delete();
    expect(NativeUuidDocument::query()->whereKey($expected)->exists())->toBeFalse()
        ->and($asset->exists())->toBeTrue()
        ->and($replacement->exists())->toBeTrue();
});
