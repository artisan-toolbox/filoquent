<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use ArtisanToolbox\Filoquent\Tests\Support\DatabaseFixtures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** @property-write string $attachment */
class ScaleDocument extends Model
{
    use HasFiloquent;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['attachment' => AsFile::class];
    }
}

it('keeps direct assignment, replacement, reading and removal bounded at large row counts', function (int $population): void {
    Storage::fake('local');
    config(['filoquent.filesystem' => 'local']);
    Schema::create('scale_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
    });

    DatabaseFixtures::seedOwners($population, 'scale_documents');
    $connection = DB::connection();
    $connection->enableQueryLog();
    $document = new ScaleDocument;
    $document->attachment = __FILE__;
    $document->save();
    expect(count($connection->getQueryLog()))->toBeLessThanOrEqual(12);

    $connection->flushQueryLog();
    $first = $document->getAttribute('attachment')?->default();
    expect($first)->not->toBeNull()
        ->and($first?->exists())->toBeTrue()
        ->and($document->getAttribute('attachment')?->toArray())->not->toBeEmpty()
        ->and($connection->getQueryLog())->toBeEmpty();

    $document->attachment = __FILE__;
    $document->save();
    expect(count($connection->getQueryLog()))->toBeLessThanOrEqual(16)
        ->and($first?->exists())->toBeTrue();

    $connection->flushQueryLog();
    $second = $document->getAttribute('attachment')?->default();
    $document->delete();
    expect(count($connection->getQueryLog()))->toBeLessThanOrEqual(16)
        ->and($second?->exists())->toBeTrue();

    $connection->disableQueryLog();
    expect($first?->path)->not->toBe($second?->path)
        ->and(DB::table('scale_documents')->count())->toBe($population);
})->with([100, 1_000_000]);
