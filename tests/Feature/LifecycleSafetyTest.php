<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\OperationCancelled;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** @property-read Assets|null $attachment */
#[Unguarded]
#[Table(name: 'lifecycle_documents')]
class LifecycleDocument extends Model
{
    use HasFiloquent;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['attachment' => AsFile::class];
    }
}

#[Table(name: 'lifecycle_documents')]
class PresentedKeyDocument extends LifecycleDocument
{
    /** @return Attribute<non-falsy-string|null, never> */
    protected function id(): Attribute
    {
        return Attribute::get(static fn (mixed $id): ?string => $id === null ? null : "document-{$id}");
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    config([
        'filoquent.filesystem' => 'local',
        'filoquent.maintenance.signing_key' => 'lifecycle-fixture-key-only',
    ]);
    Artisan::call('migrate');
    Schema::create('lifecycle_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
    });
});

it('keeps physical ownership when a primary key accessor changes its presentation', function (?int $assigned): void {
    config(['filoquent.maintenance.models' => [PresentedKeyDocument::class]]);
    $document = new PresentedKeyDocument(['attachment' => __FILE__]);

    if ($assigned !== null) {
        $document->setAttribute('id', $assigned);
    }
    $document->save();
    $key = $assigned ?? 1;
    $asset = $document->attachment?->default();

    expect($document->getKey())->toBe("document-{$key}")
        ->and((string) DB::table('lifecycle_documents')->value('id'))->toBe((string) $key);

    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0);
    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(0)
        ->and($asset?->exists())->toBeTrue();

    $document->setAttribute('attachment', __FILE__);
    $document->save();
    $replacement = $document->attachment?->default();
    expect($asset?->exists())->toBeTrue()->and($replacement?->exists())->toBeTrue();
    $document->delete();
    $this->travel(1)->days();
    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and($replacement?->exists())->toBeTrue()
        ->and(DB::table('filoquent_quarantine')->pluck('path')->all())->toEqualCanonicalizing([$asset?->path, $replacement?->path]);
})->with([null, 41]);

it('preserves committed model state when a postcommit callback fails', function (string $hook, bool $openTransaction): void {
    $callback = static function () use ($openTransaction): never {
        if ($openTransaction) {
            DB::beginTransaction();
            DB::table('lifecycle_documents')->insert(['id' => 42]);
        }

        throw new RuntimeException('Committed notification failed.');
    };

    if ($hook === 'event') {
        Event::listen(TransactionCommitted::class, $callback);
    } else {
        LifecycleDocument::saved(static function () use ($hook, $callback): void {
            if ($hook === 'nested') {
                DB::transaction(static fn () => DB::afterCommit($callback));
            } else {
                DB::afterCommit($callback);
            }
        });
    }

    $document = new LifecycleDocument(['attachment' => __FILE__]);
    expect(fn (): bool => $document->save())->toThrow(RuntimeException::class, 'Committed notification failed.');

    if ($openTransaction) {
        expect(DB::transactionLevel())->toBe(1)
            ->and(DB::table('lifecycle_documents')->where('id', 42)->exists())->toBeTrue();
        DB::rollBack();
    }

    $asset = $document->attachment?->default();
    expect($document->exists)->toBeTrue()
        ->and($document->getRawOriginal('id'))->toBe(1)
        ->and($document->isDirty())->toBeFalse()
        ->and($asset?->exists())->toBeTrue()
        ->and(DB::table('lifecycle_documents')->count())->toBe(1)
        ->and($document->fresh()?->attachment?->default()?->path)->toBe($document->attachment?->default()?->path);

    Event::forget(TransactionCommitted::class);
    expect($document->saveQuietly())->toBeTrue()
        ->and(DB::table('lifecycle_documents')->count())->toBe(1)
        ->and($document->attachment?->default()?->path)->toBe($asset?->path);
})->with(['root', 'nested', 'event'])->with([false, true]);

it('propagates a postcommit cancellation exception after keeping committed state', function (): void {
    LifecycleDocument::saved(static fn () => DB::afterCommit(static fn () => throw new OperationCancelled));
    $document = new LifecycleDocument(['attachment' => __FILE__]);

    expect(fn (): bool => $document->save())->toThrow(OperationCancelled::class)
        ->and($document->exists)->toBeTrue()
        ->and(DB::table('lifecycle_documents')->count())->toBe(1);
});

it('restores pending model state and releases the connection after a failed commit', function (string $failure): void {
    // MySQL validates foreign keys before commit, so its commit failure uses Laravel's committing hook.
    $deferred = $failure === 'constraint' && DB::getDriverName() !== 'mysql';

    if ($deferred) {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }
        DB::statement('CREATE TABLE lifecycle_parents (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE lifecycle_children (parent_id INTEGER REFERENCES lifecycle_parents(id) DEFERRABLE INITIALLY DEFERRED)');
        LifecycleDocument::saved(static fn () => DB::table('lifecycle_children')->insert(['parent_id' => 42]));
    } else {
        Event::listen(TransactionCommitting::class, static fn () => throw new RuntimeException('Commit vetoed.'));
    }
    $document = new LifecycleDocument(['attachment' => __FILE__]);

    expect(fn (): bool => $document->save())->toThrow($deferred ? PDOException::class : RuntimeException::class)
        ->and($document->exists)->toBeFalse()
        ->and($document->getRawOriginal('id'))->toBeNull()
        ->and(DB::transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse()
        ->and(DB::table('lifecycle_documents')->count())->toBe(0);

    Event::forget(TransactionCommitting::class);
    expect($document->saveQuietly())->toBeTrue()
        ->and($document->attachment?->default()?->exists())->toBeTrue()
        ->and(DB::table('lifecycle_documents')->count())->toBe(1)
        ->and($document->fresh()?->attachment?->default()?->path)->toBe($document->attachment?->default()?->path);
})->with(['constraint', 'listener']);

it('preserves the original exception when an application rollback callback fails', function (): void {
    LifecycleDocument::saved(static function (): void {
        DB::afterRollBack(static fn () => throw new RuntimeException('Rollback notification failed.'));

        throw new RuntimeException('Observer failed.');
    });
    $document = new LifecycleDocument(['attachment' => __FILE__]);

    expect(fn (): bool => $document->save())->toThrow(RuntimeException::class, 'Observer failed.')
        ->and($document->exists)->toBeFalse()
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse()
        ->and(DB::table('lifecycle_documents')->count())->toBe(0);
});

it('releases the transaction before writing when its manager does not track the connection', function (): void {
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $document = new LifecycleDocument(['attachment' => __FILE__]);

    expect(fn (): bool => $document->save())->toThrow(FiloquentException::class, 'The connection must use the application database transaction manager.')
        ->and($document->exists)->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(DB::table('lifecycle_documents')->count())->toBe(0);
});

it('keeps a permanent deletion committed when its postcommit callback fails', function (): void {
    config(['filoquent.maintenance.models' => [LifecycleDocument::class]]);
    $document = LifecycleDocument::query()->create(['attachment' => __FILE__]);
    $asset = $document->attachment?->default();
    LifecycleDocument::deleted(static fn () => DB::afterCommit(static fn () => throw new RuntimeException('Committed delete notification failed.')));

    expect(fn (): ?bool => $document->delete())->toThrow(RuntimeException::class)
        ->and($document->exists)->toBeFalse()
        ->and(DB::table('lifecycle_documents')->count())->toBe(0)
        ->and($asset?->exists())->toBeTrue();
    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->value('path'))->toBe($asset?->path)
        ->and($asset?->exists())->toBeTrue();
});
