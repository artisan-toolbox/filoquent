<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Support\ManagedIndex;
use ArtisanToolbox\Filoquent\Support\PhysicalOwner;
use ArtisanToolbox\Filoquent\Tests\Fixtures\PathDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('creates the managed UUID index with a new Filoquent column', function (): void {
    Schema::create('automatically_indexed_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
    });

    DB::table('automatically_indexed_documents')->insert(['attachment' => null]);
    expect(ManagedIndex::ready(DB::connection(), 'automatically_indexed_documents', 'attachment'))->toBeTrue();

    Schema::table('automatically_indexed_documents', fn (Blueprint $table) => $table->indexFiloquentColumn('attachment'));

    $row = (array) DB::table('automatically_indexed_documents')->first();
    expect(array_keys($row))->toBe(['id', 'attachment'])->and($row['attachment'])->toBeNull();
});

it('adds and drops a Filoquent column and its index without removing another file column', function (): void {
    Schema::create('documents_with_cover', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
    });
    $id = DB::table('documents_with_cover')->insertGetId(['attachment' => null]);

    Schema::table('documents_with_cover', function (Blueprint $table): void {
        $table->filoquent('cover')->nullable();
        $table->indexFiloquentColumn('cover');
    });
    expect(ManagedIndex::ready(DB::connection(), 'documents_with_cover', 'cover'))->toBeTrue()
        ->and(DB::table('documents_with_cover')->where('id', $id)->first()->cover)->toBeNull();

    Schema::table('documents_with_cover', fn (Blueprint $table) => $table->dropFiloquentColumn('cover'));

    expect(Schema::hasColumn('documents_with_cover', 'cover'))->toBeFalse()
        ->and(Schema::hasIndex('documents_with_cover', ManagedIndex::name('documents_with_cover', 'cover')))->toBeFalse()
        ->and(ManagedIndex::ready(DB::connection(), 'documents_with_cover', 'attachment'))->toBeTrue()
        ->and(DB::table('documents_with_cover')->where('id', $id)->exists())->toBeTrue();
});

it('keeps an existing unindexed column unindexed when changing its definition', function (): void {
    Schema::create('unindexed_documents', function (Blueprint $table): void {
        $table->id();
        $table->json('attachment');
    });

    Schema::table('unindexed_documents', fn (Blueprint $table) => $table->filoquent('attachment')->nullable()->change());

    DB::table('unindexed_documents')->insert(['attachment' => null]);
    expect(ManagedIndex::ready(DB::connection(), 'unindexed_documents', 'attachment'))->toBeFalse();
});

it('indexes upload generations and blocks ambiguous legacy documents', function (): void {
    Schema::create('indexed_documents', function (Blueprint $table): void {
        $table->id();
        $table->json('attachment')->nullable();
        $table->indexFiloquentColumn('attachment');
    });
    $db = DB::connection();
    $id = (string) Str::uuid();
    $manifest = json_encode(['format' => 2, 'upload' => $id, 'root' => 'assets/example', 'disk' => 'local', 'assets' => ['original' => ['relative' => 'document.pdf', 'default' => true]]], JSON_THROW_ON_ERROR);
    DB::table('indexed_documents')->insert([['attachment' => $manifest], ['attachment' => null]]);
    expect(ManagedIndex::ready($db, 'indexed_documents', 'attachment'))->toBeTrue()
        ->and(ManagedIndex::hasUntrusted($db, 'indexed_documents', 'attachment'))->toBeFalse()
        ->and(count(ManagedIndex::lookup($db, 'indexed_documents', 'attachment', [$id])))->toBe(1);
    DB::table('indexed_documents')->insert(['attachment' => '{"original":{"path":"legacy"}}']);
    expect(ManagedIndex::hasUntrusted($db, 'indexed_documents', 'attachment'))->toBeTrue();
    Schema::table('indexed_documents', fn (Blueprint $table) => $table->renameFiloquentColumn('attachment', 'avatar'));
    expect(ManagedIndex::ready($db, 'indexed_documents', 'avatar'))->toBeTrue()
        ->and(ManagedIndex::ready($db, 'indexed_documents', 'attachment'))->toBeFalse()
        ->and(ManagedIndex::lookup($db, 'indexed_documents', 'avatar', [$id]) !== [])->toBeTrue();
    Schema::table('indexed_documents', fn (Blueprint $table) => $table->renameFiloquentColumn('avatar', 'attachment'));
    expect(ManagedIndex::ready($db, 'indexed_documents', 'attachment'))->toBeTrue();
});

it('rejects an ordinary index with the expected UUID index name', function (): void {
    Schema::create('ordinary_documents', function (Blueprint $table): void {
        $table->id();
        $table->json('avatar')->nullable();
        $table->index('id', ManagedIndex::name('ordinary_documents', 'avatar'));
    });
    expect(ManagedIndex::ready(DB::connection(), 'ordinary_documents', 'avatar'))->toBeFalse();
});

it('rebuilds the MySQL preview index without changing the owning manifest', function (): void {
    $connection = DB::connection();
    $expression = ManagedIndex::expression($connection, 'attachment');
    $name = ManagedIndex::name('preview_mysql_documents', 'attachment');
    Schema::create('preview_mysql_documents', function (Blueprint $table) use ($expression, $name): void {
        $table->id();
        $table->json('attachment');
        $table->rawIndex('('.$expression.')', $name);
    });
    $uuid = (string) Str::uuid();
    $manifest = json_encode(['format' => 2, 'upload' => $uuid, 'assets' => ['original' => ['relative' => 'file.txt']]], JSON_THROW_ON_ERROR);
    DB::table('preview_mysql_documents')->insert(['attachment' => $manifest]);
    expect(ManagedIndex::ready($connection, 'preview_mysql_documents', 'attachment'))->toBeFalse();
    expect(ManagedIndex::lookup($connection, 'preview_mysql_documents', 'attachment', [$uuid], indexed: false))->toHaveCount(1);
    $before = DB::table('preview_mysql_documents')->value('attachment');

    Schema::table('preview_mysql_documents', fn (Blueprint $table) => $table->indexFiloquentColumn('attachment'));

    expect(ManagedIndex::ready($connection, 'preview_mysql_documents', 'attachment'))->toBeTrue()
        ->and(ManagedIndex::lookup($connection, 'preview_mysql_documents', 'attachment', [$uuid]))->toHaveCount(1)
        ->and(DB::table('preview_mysql_documents')->value('attachment'))->toBe($before);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'mysql', 'Requires the MySQL preview index.');

it('previews generates and verifies a reversible rename without moving stored bytes', function (): void {
    $previous = database_path();
    $directory = sys_get_temp_dir().'/filoquent-owner-rename-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($directory.'/migrations');
    app()->useDatabasePath($directory);

    try {
        Storage::fake('local');
        config(['filoquent.filesystem' => 'local', 'filoquent.maintenance.models' => [PathDocument::class]]);
        Schema::create('path_documents', function (Blueprint $table): void {
            $table->id();
            $table->json('portrait')->nullable();
        });
        $arguments = ['from-model' => 'Historic\\Document', 'from-column' => 'portrait', 'to-model' => PathDocument::class, 'to-column' => 'attachment'];
        $path = 'assets/'.hash('sha1', 'Historic\\Document::portrait').'/'.Str::uuid7().'/document.txt';
        Storage::disk('local')->put($path, 'original');
        $manifest = json_encode(['original' => ['filesystem' => 'local', 'path' => $path, 'default' => true]], JSON_THROW_ON_ERROR);
        DB::table('path_documents')->insert(['id' => 7, 'portrait' => $manifest]);
        expect(Artisan::call('filoquent:make-owner-rename', $arguments))->toBe(0)
            ->and(File::files($directory.'/migrations'))->toBeEmpty()
            ->and(Artisan::call('filoquent:make-owner-rename', $arguments + ['--write' => true]))->toBe(0);
        $generated = File::files($directory.'/migrations');
        expect($generated)->toHaveCount(1)
            ->and(Artisan::call('filoquent:make-owner-rename', $arguments + ['--write' => true]))->toBe(1);
        $migration = require $generated[0]->getPathname();
        $before = DB::table('path_documents')->value('portrait');
        $migration->up();
        expect(Artisan::call('filoquent:verify-owner-rename', $arguments))->toBe(1);
        config(['filoquent.maintenance.aliases' => [['from_model' => 'Historic\\Document', 'from_column' => 'portrait', 'to_model' => PathDocument::class, 'to_column' => 'attachment']]]);
        expect(Artisan::call('filoquent:verify-owner-rename', $arguments + ['--owner-key' => [7]]))->toBe(0)
            ->and(Artisan::call('filoquent:verify-owner-rename', $arguments + ['--owner-key' => [8]]))->toBe(1);
        $migration->down();
        expect(DB::table('path_documents')->value('portrait'))->toBe($before)
            ->and(Storage::disk('local')->get($path))->toBe('original');
    } finally {
        app()->useDatabasePath($previous);
        File::deleteDirectory($directory);
    }
});

it('previews a class-only rename for a removed model and rejects a wrong writer', function (): void {
    $arguments = ['from-model' => 'Historic\\Document', 'from-column' => 'attachment', 'to-model' => PathDocument::class, 'to-column' => 'attachment'];
    expect(Artisan::call('filoquent:make-owner-rename', $arguments + ['--write' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('model-only')
        ->and(Artisan::call('filoquent:make-owner-rename', $arguments + ['--connection' => 'wrong-writer']))->toBe(1);
});

it('uses the managed UUID index for a batched lookup on the writer', function (): void {
    Schema::create('generations', function (Blueprint $table): void {
        $table->id();
        $table->json('file');
        $table->indexFiloquentColumn('file');
    });

    $connection = DB::connection();
    $template = ['format' => 2, 'upload' => '', 'root' => 'assets/'.str_repeat('a', 40), 'disk' => 'local', 'assets' => ['original' => ['relative' => 'file.txt', 'default' => true]]];
    $id = '';
    for ($page = 0; $page < 40; $page++) {
        $rows = [];
        for ($item = 0; $item < 500; $item++) {
            $id = (string) Str::uuid();
            $template['upload'] = $id;
            $rows[] = ['file' => json_encode($template, JSON_THROW_ON_ERROR)];
        }
        $connection->table('generations')->insert($rows);
    }

    $uuids = [$id];
    while (count($uuids) < 250) {
        $uuids[] = (string) Str::uuid();
    }
    $driver = $connection->getDriverName();
    $connection->statement($driver === 'mysql' ? 'ANALYZE TABLE generations' : 'ANALYZE generations');
    $connection->enableQueryLog();
    expect(ManagedIndex::lookup($connection, 'generations', 'file', $uuids))->toHaveCount(1);
    $query = $connection->getQueryLog()[0];
    $connection->disableQueryLog();
    $plan = match ($driver) {
        'sqlite' => 'EXPLAIN QUERY PLAN',
        'mysql' => 'EXPLAIN FORMAT=TRADITIONAL',
        default => 'EXPLAIN',
    };
    $rows = $connection->select($plan.' '.$query['query'], $query['bindings'], false);
    $index = ManagedIndex::name('generations', 'file');

    if ($driver === 'mysql') {
        expect($rows[0]->key)->toBe($index)->and($rows[0]->type)->toBe('range');
    } elseif ($driver === 'sqlite') {
        expect(collect($rows)->pluck('detail')->implode(' '))->toContain('SEARCH generations USING INDEX '.$index);
    } else {
        expect(json_encode($rows, JSON_THROW_ON_ERROR))->toContain($index);
    }
});

it('finds the index through the writer canonical spelling of a mixed-case table', function (): void {
    Schema::create('IndexedPortraits', function (Blueprint $table): void {
        $table->id();
        $table->json('portrait')->nullable();
        $table->indexFiloquentColumn('portrait');
    });

    $writer = DB::connection();
    $canonical = (new PhysicalOwner($writer))->canonical('IndexedPortraits');
    expect(ManagedIndex::ready($writer, $canonical, 'portrait'))->toBeTrue()
        ->and(ManagedIndex::hasUntrusted($writer, $canonical, 'portrait'))->toBeFalse();
});
