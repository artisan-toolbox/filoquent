<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use ArtisanToolbox\Filoquent\Management\AssetlessInspector;
use ArtisanToolbox\Filoquent\Management\MaintenanceSummary;
use ArtisanToolbox\Filoquent\Management\SummaryMail;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

#[Table(name: 'management_documents')]
final class PassiveManagementDocument extends Model
{
    use HasFiloquent;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['attachment' => AsFile::class];
    }
}

beforeEach(function (): void {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('p', 32)),
        'filoquent.maintenance.models' => [PassiveManagementDocument::class],
        'filoquent.filesystem' => 'local',
    ]);
    Artisan::call('migrate');

    Schema::create('management_documents', function (Blueprint $table): void {
        $table->id();
        $table->json('attachment')->nullable();
        $table->softDeletes();
    });

    Storage::fake('local');
});

function managementScope(): ManagedScope
{
    return new ManagedScope(
        connection: DB::connection(),
        model: 'App\\Models\\ManagementDocument',
        table: 'management_documents',
        column: 'attachment',
        primaryKey: 'id',
        disk: 'local',
        prefix: 'assets/documents',
        revision: str_repeat('a', 64),
    );
}

function managementManifest(string $path, string $filesystem = 'local'): string
{
    return json_encode(['original' => ['filesystem' => $filesystem, 'path' => $path, 'default' => true]], JSON_THROW_ON_ERROR);
}

it('renders the maintenance dashboard in the application language', function (string $locale, string $language, string $title, string $search, string $empty): void {
    app()->instance('env', 'local');
    app()->setLocale($locale);
    app()->setFallbackLocale('en');

    $this->get(route('filoquent.dashboard'))
        ->assertOk()
        ->assertSee('name="per_page"', false)
        ->assertSee('value="25" selected', false)
        ->assertSee('<html lang="'.$language.'">', false)
        ->assertSee('<title>'.$title.' · Filoquent</title>', false)
        ->assertSee('<h1>'.$title.'</h1>', false)
        ->assertSee('aria-label="'.$search.'"', false)
        ->assertSee($empty)
        ->assertDontSee('filoquent::management.');
})->with([
    'English' => ['en', 'en', 'Storage maintenance', 'Search maintenance findings', 'No files are in quarantine.'],
    'Spanish' => ['es', 'es', 'Mantenimiento del almacenamiento', 'Buscar incidencias de mantenimiento', 'No hay archivos en cuarentena.'],
    'Brazilian Portuguese' => ['pt_BR', 'pt-BR', 'Manutenção do armazenamento', 'Pesquisar ocorrências de manutenção', 'Nenhum arquivo está em quarentena.'],
    'English fallback' => ['fr', 'en', 'Storage maintenance', 'Search maintenance findings', 'No files are in quarantine.'],
]);

it('localizes the missing file action and its confirmation while preserving file details', function (): void {
    app()->instance('env', 'local');
    app()->setLocale('pt_BR');
    $id = str_repeat('a', 64);
    DB::table('filoquent_assetless')->insert([
        'id' => $id, 'route' => str_repeat('b', 64), 'owner' => '42', 'variant' => 'original',
        'disk' => 'local', 'path' => 'uploads/A&B.png', 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);

    $this->get(route('filoquent.dashboard'))
        ->assertOk()
        ->assertSee('0 ocorrências no total')
        ->assertSee('1 ocorrência no total')
        ->assertSee('1 ocorrência nesta página')
        ->assertSee('aria-label="Marcar uploads/A&amp;B.png do proprietário 42, variante original, como revisado"', false)
        ->assertSee('Marcar como revisado');

    $token = str_repeat('t', 40);
    $this->withSession(['_token' => $token])
        ->post(route('filoquent.assetless.acknowledge', ['id' => $id]), ['_token' => $token])
        ->assertRedirect()
        ->assertSessionHas('filoquent_status', 'Arquivo ausente marcado como revisado.');
});

it('acknowledges an exact missing asset on a soft-deleted owner and clears the finding when that object returns', function (): void {
    app()->instance('env', 'local');
    $id = DB::table('management_documents')->insertGetId([
        'attachment' => managementManifest('assets/documents/missing.png'),
        'deleted_at' => now(),
    ]);
    $inspector = resolve(AssetlessInspector::class);
    $preview = $inspector->scan(managementScope(), null, null, 10, false);

    expect($preview['counts']['missing'])->toBe(1)
        ->and(DB::table('filoquent_assetless')->count())->toBe(0);

    $inspector->scan(managementScope(), null, null, 10, true);
    $finding = DB::table('filoquent_assetless')->where('owner', (string) $id)->value('id');
    expect($finding)->toBeString();

    $this->get(route('filoquent.dashboard'))->assertOk()->assertSee('assets/documents/missing.png')->assertSee('name="_token"', false);
    $acknowledge = route('filoquent.assetless.acknowledge', ['id' => $finding]);
    $this->post($acknowledge)->assertStatus(419);
    $token = str_repeat('a', 40);
    $this->withSession(['_token' => $token])->post($acknowledge, ['_token' => $token])->assertRedirect();
    $acknowledgement = DB::table('filoquent_assetless')->where('id', $finding)->value('acknowledged_at');
    expect($acknowledgement)->not->toBeNull();
    $this->withSession(['_token' => $token])->post($acknowledge, ['_token' => $token])->assertRedirect();

    $continued = $inspector->scan(managementScope(), null, null, 10, true);
    expect($continued['counts']['missing'])->toBe(0)
        ->and($continued['counts']['acknowledged'])->toBe(1)
        ->and(DB::table('filoquent_assetless')->where('id', $finding)->value('acknowledged_at'))->toBe($acknowledgement);

    $this->get(route('filoquent.dashboard'))->assertOk()->assertDontSee('assets/documents/missing.png');
    $this->get(route('filoquent.dashboard', ['reviewed' => true]))->assertOk()->assertSee('assets/documents/missing.png');

    Storage::disk('local')->put('assets/documents/missing.png', 'restored');
    $restored = $inspector->revisit(managementScope(), null, null, 10, true);

    expect($restored['counts']['restored'])->toBe(1)
        ->and(DB::table('filoquent_assetless')->count())->toBe(0);
});

it('clears findings for removed owners and leaves inconclusive storage access out of the warning list', function (): void {
    $removed = DB::table('management_documents')->insertGetId(['attachment' => managementManifest('assets/documents/removed.png')]);
    DB::table('management_documents')->insert(['attachment' => managementManifest('assets/documents/unknown.png', 'missing-disk')]);

    $inspector = resolve(AssetlessInspector::class);
    $initial = $inspector->scan(managementScope(), null, null, 10, true);

    expect($initial['counts']['missing'])->toBe(1)
        ->and($initial['counts']['errors'])->toBe(1)
        ->and(DB::table('filoquent_assetless')->count())->toBe(1);

    DB::table('management_documents')->where('id', $removed)->delete();
    $revisited = $inspector->revisit(managementScope(), null, null, 10, true);

    expect($revisited['counts']['restored'])->toBe(1)
        ->and(DB::table('filoquent_assetless')->count())->toBe(0);
});

it('does not record a negative probe after the owner changes the referenced object', function (): void {
    $path = 'assets/documents/replaced.png';
    $id = DB::table('management_documents')->insertGetId(['attachment' => managementManifest($path)]);
    $local = Storage::disk('local');
    $adapter = Mockery::mock(FilesystemAdapter::class);
    $adapter->shouldReceive('getConfig')->andReturn($local->getConfig());
    $adapter->shouldReceive('getAdapter')->andReturn($local->getAdapter());
    $adapter->shouldReceive('fileExists')->with($path)->once()->andReturnUsing(function () use ($id): bool {
        DB::table('management_documents')->where('id', $id)->update(['attachment' => managementManifest('assets/documents/new.png')]);

        return false;
    });
    Storage::set('local', $adapter);

    $result = resolve(AssetlessInspector::class)->scan(managementScope(), null, null, 10, true);

    expect($result['counts']['checked'])->toBe(1)
        ->and($result['counts']['missing'])->toBe(0)
        ->and(DB::table('filoquent_assetless')->count())->toBe(0);
});

it('previews, records, and emails findings through the registered health command', function (): void {
    DB::table('management_documents')->insert(['attachment' => managementManifest('assets/documents/missing.png')]);
    Mail::fake();
    config(['filoquent.maintenance.recipients' => ['ops@example.test']]);

    expect(Artisan::call('filoquent:health'))->toBe(1)
        ->and(DB::table('filoquent_assetless')->count())->toBe(0);
    Mail::assertNothingSent();

    expect(Artisan::call('filoquent:health', ['--apply' => true, '--notify' => true]))->toBe(1)
        ->and(DB::table('filoquent_assetless')->count())->toBe(1);
    Mail::assertSent(MaintenanceSummary::class, static fn (MaintenanceSummary $mail): bool => $mail->hasTo('ops@example.test')
        && $mail->counts['missing'] === 1);

    DB::table('filoquent_assetless')->update(['acknowledged_at' => '2026-11-01 00:00:00']);
    $logger = Log::spy();
    expect(Artisan::call('filoquent:health', ['--apply' => true]))->toBe(0);
    $logger->shouldNotHaveReceived('warning');
    $logger->shouldHaveReceived('info')->with('Filoquent asset health check completed.', Mockery::on(
        static fn (array $counts): bool => $counts['acknowledged'] === 1 && $counts['missing'] === 0,
    ))->once();
});

it('resumes a bounded assetless scan without extending its original upper bound', function (): void {
    DB::table('management_documents')->insert([
        ['attachment' => managementManifest('assets/documents/first.png')],
        ['attachment' => managementManifest('assets/documents/second.png')],
    ]);

    expect(Artisan::call('filoquent:health', ['--apply' => true, '--limit' => 1]))->toBe(1);
    expect(preg_match('/Resume the partial scan at (\\{[^\\r\\n]+\\})/', Artisan::output(), $result))->toBe(1);
    $position = json_decode($result[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
    DB::table('management_documents')->insert(['attachment' => managementManifest('assets/documents/third.png')]);

    expect(Artisan::call('filoquent:health', [
        '--apply' => true,
        '--scope' => $position['route'],
        '--after' => $position['after'],
        '--through' => $position['through'],
    ]))->toBe(1);
    expect(DB::table('filoquent_assetless')->orderBy('path')->pluck('path')->all())->toBe([
        'assets/documents/first.png', 'assets/documents/second.png',
    ]);
});

it('only opens the production panel and its state-changing route when the declared gate authorizes access', function (): void {
    app()->instance('env', 'production');
    $id = str_repeat('b', 64);
    $dashboard = route('filoquent.dashboard');
    $acknowledge = route('filoquent.assetless.acknowledge', ['id' => $id]);
    $token = str_repeat('b', 40);

    Gate::before(static fn (?Authenticatable $user): bool => true);
    $this->get($dashboard)->assertForbidden();
    $this->withSession(['_token' => $token])->post($acknowledge, ['_token' => $token])->assertForbidden();

    Gate::define('viewFiloquent', static fn (?Authenticatable $user): bool => true);
    $this->get($dashboard)->assertOk();
    $this->withSession(['_token' => $token])->post($acknowledge, ['_token' => $token])->assertNotFound();
});

it('honors a denied management gate outside the local environment', function (): void {
    app()->instance('env', 'production');
    Gate::define('viewFiloquent', static fn (?Authenticatable $user): bool => false);

    $this->get(route('filoquent.dashboard'))->assertForbidden();
});

it('shows pending quarantine entries without exposing the storage deletion proof', function (): void {
    app()->instance('env', 'local');
    $candidate = [
        'id' => str_repeat('c', 64),
        'route' => str_repeat('a', 64),
        'upload' => 'eb223880-1fea-492a-ae58-526106291d35',
        'disk' => 'local',
        'path' => 'assets/documents/quarantine.png',
        'proof' => 'internal-delete-proof',
        'first_absent_at' => '2026-10-25 00:00:00',
        'last_absent_on' => '2026-11-22',
        'checks' => 29,
        'next_check_on' => '2026-11-23',
        'authorized' => false,
        'updated_at' => '2026-11-22 02:00:00',
    ];
    DB::table('filoquent_quarantine')->insert($candidate);

    $this->get(route('filoquent.dashboard'))
        ->assertOk()
        ->assertSee('assets/documents/quarantine.png')
        ->assertSee('29')
        ->assertDontSee('internal-delete-proof');
});

it('sends opted-in aggregate maintenance email without selecting sensitive details', function (): void {
    Mail::fake();
    $summary = resolve(SummaryMail::class);

    expect($summary->send(['deleted' => 4]))->toBeFalse();
    Mail::assertNothingSent();

    config(['filoquent.maintenance.recipients' => ['ops@example.test', 'ops@example.test', 'invalid-address']]);

    expect($summary->send(['deleted' => 4, 'missing' => 2, 'internal' => 3]))->toBeTrue();
    Mail::assertSent(MaintenanceSummary::class, function (MaintenanceSummary $mail): bool {
        $mail->assertSeeInText('Deleted files: 4')->assertSeeInText('Open missing-file findings: 2');

        return $mail->hasTo('ops@example.test') && $mail->counts === ['deleted' => 4, 'missing' => 2];
    });
    Mail::assertSentCount(1);
});

it('finds literal filenames and full paths on the selected disk without selecting other occurrences', function (): void {
    app()->instance('env', 'local');
    $longName = str_repeat('x', 193).'_%é.jpg';
    foreach ([
        ['uploads/'.$longName, 'local'],
        ['archive/'.$longName, 'backup'],
        ['different-disk/'.$longName, 'Local'],
        ['uploads/'.str_replace('é', 'É', $longName), 'local'],
        ['uploads/'.str_replace('_%', 'ab', $longName), 'local'],
    ] as $key => [$path, $disk]) {
        DB::table('filoquent_assetless')->insert([
            'id' => hash('sha256', (string) $key), 'route' => str_repeat('a', 64), 'owner' => (string) $key,
            'variant' => 'original', 'disk' => $disk, 'path' => $path, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    $this->get(route('filoquent.dashboard', ['q' => $longName]))->assertOk()
        ->assertSee('uploads/'.$longName)->assertSee('archive/'.$longName)
        ->assertDontSee('uploads/'.str_replace('é', 'É', $longName))->assertDontSee('uploads/'.str_replace('_%', 'ab', $longName));
    $this->get(route('filoquent.dashboard', ['q' => $longName, 'disk' => 'local']))->assertOk()
        ->assertSee('uploads/'.$longName)->assertDontSee('archive/'.$longName)->assertDontSee('different-disk/'.$longName);
    $this->get(route('filoquent.dashboard', ['q' => 'archive/'.$longName]))->assertOk()
        ->assertSee('archive/'.$longName)->assertDontSee('uploads/'.$longName);
    $this->get(route('filoquent.dashboard', ['q' => ['bad']]))->assertBadRequest();
});

it('pages both reports independently while retaining filters and acknowledgements', function (): void {
    app()->instance('env', 'local');
    app()->setLocale('es');
    $candidates = $missing = [];
    for ($i = 1; $i <= 56; $i++) {
        $row = [
            'id' => str_pad((string) $i, 64, '0', STR_PAD_LEFT),
            'route' => str_repeat('a', 64), 'disk' => 'local',
            'path' => 'uploads/'.$i.'/cover.png',
        ];
        $candidates[] = $row + [
            'upload' => 'eb223880-1fea-492a-ae58-526106291d35', 'proof' => 'private-proof',
            'first_absent_at' => '2026-10-25 00:00:00', 'last_absent_on' => '2026-11-22',
            'checks' => 3, 'next_check_on' => '2026-11-23', 'authorized' => false, 'updated_at' => now(),
        ];
        $missing[] = $row + [
            'owner' => (string) $i, 'variant' => 'cover', 'first_seen_at' => now(), 'last_seen_at' => now(),
            'acknowledged_at' => $i > 50 ? now() : null,
        ];
    }
    DB::table('filoquent_quarantine')->insert($candidates);
    DB::table('filoquent_assetless')->insert($missing);

    $filters = ['connection' => DB::getDefaultConnection(), 'q' => 'cover.png', 'disk' => 'local'];
    DB::connection()->enableQueryLog();
    $first = $this->get(route('filoquent.dashboard', $filters))->assertOk()
        ->assertSee('56 incidencias en total')
        ->assertSee('50 incidencias en total')
        ->assertSee('25 incidencias en esta página')
        ->assertSee('aria-label="Páginas de cuarentena"', false)
        ->assertSee('Página siguiente')
        ->assertSee('uploads/25/cover.png')->assertDontSee('uploads/26/cover.png');
    $tableQueries = collect(DB::connection()->getQueryLog())->pluck('query')->filter(
        static fn (string $query): bool => str_contains($query, 'filoquent_quarantine') || str_contains($query, 'filoquent_assetless'),
    );
    expect($tableQueries)->toHaveCount(4);
    $counts = $tableQueries->filter(static fn (string $query): bool => str_contains(strtolower($query), 'count('));
    expect($counts)->toHaveCount(2);
    foreach ($tableQueries->diff($counts) as $query) {
        expect(strtolower($query))->toContain('limit 26')->not->toContain('offset');
    }

    $nextQuarantine = $first->viewData('quarantine')->nextPageUrl();
    $this->assertIsString($nextQuarantine);
    $secondQuarantine = $this->get($nextQuarantine)->assertOk();
    expect($secondQuarantine->viewData('quarantine')->items()[0]->path)->toBe('uploads/26/cover.png')
        ->and($secondQuarantine->viewData('assetless')->items()[0]->path)->toBe('uploads/1/cover.png');
    $nextMissing = $secondQuarantine->viewData('assetless')->nextPageUrl();
    $this->assertIsString($nextMissing);
    $secondBoth = $this->get($nextMissing)->assertOk()
        ->assertSee('56 incidencias en total')->assertSee('50 incidencias en total')
        ->assertSee('uploads/26/cover.png')->assertDontSee('uploads/1/cover.png');
    expect($secondBoth->viewData('quarantine')->items()[0]->path)->toBe('uploads/26/cover.png')
        ->and($secondBoth->viewData('assetless')->items()[0]->path)->toBe('uploads/26/cover.png')
        ->and($secondBoth->viewData('filters'))->toEqual($filters);
    $previous = $secondBoth->viewData('assetless')->previousPageUrl();
    $this->assertIsString($previous);
    $back = $this->get($previous)->assertOk();
    expect($back->viewData('quarantine')->items()[0]->path)->toBe('uploads/26/cover.png')
        ->and($back->viewData('assetless')->items()[0]->path)->toBe('uploads/1/cover.png');

    $reviewed = $this->get(route('filoquent.dashboard', ['reviewed' => '1'] + $filters))->assertOk();
    $reviewed->assertSee('Fecha de revisión (UTC)')->assertSee('6 incidencias en esta página');
    expect($reviewed->viewData('assetless')->count())->toBe(6);
    $this->get(route('filoquent.dashboard', ['per_page' => 10, 'q' => 'cover.png']))
        ->assertOk()->assertSee('value="10" selected', false)
        ->assertSee('uploads/10/cover.png')->assertDontSee('uploads/11/cover.png')
        ->assertSee('per_page=10')->assertSee('50 incidencias en total');
    $this->get(route('filoquent.dashboard', ['per_page' => 50, 'q' => 'uploads/25/cover.png']))
        ->assertOk()->assertSee('value="50" selected', false)
        ->assertSee('1 incidencia en total')->assertSee('1 incidencia en esta página');
    $this->get(route('filoquent.dashboard', ['disk' => 'other']))
        ->assertOk()->assertSee('0 incidencias en total')->assertDontSee('uploads/1/cover.png');
    $this->get(route('filoquent.dashboard', ['per_page' => 100] + $filters))
        ->assertOk()->assertSee('uploads/56/cover.png')->assertSee('56 incidencias en esta página');
    $token = str_repeat('t', 40);
    $this->withSession(['_token' => $token])->post(route('filoquent.assetless.acknowledge', ['id' => $missing[25]['id']] + $filters), ['_token' => $token])
        ->assertRedirect(route('filoquent.dashboard', $filters).'#missing-files');
    expect(DB::table('filoquent_assetless')->whereNotNull('acknowledged_at')->count())->toBe(7);
});

it('rejects unsupported page sizes before querying the reports', function (mixed $size): void {
    app()->instance('env', 'local');
    $this->get(route('filoquent.dashboard', ['per_page' => $size]))->assertBadRequest();
})->with([0, -1, 11, 101, '25x', [['25']]]);

it('rejects malformed cursors and unknown connections after checking access', function (): void {
    $badCursor = (new Cursor(['path' => 'unrelated']))->encode();
    $url = route('filoquent.dashboard', ['quarantine' => $badCursor]);
    app()->instance('env', 'production');
    $this->get($url)->assertForbidden();
    app()->instance('env', 'local');
    $this->get($url)->assertBadRequest();
    $this->get(route('filoquent.dashboard', ['assetless' => ['invalid']]))->assertBadRequest();
    $this->get(route('filoquent.dashboard', ['connection' => 'foreign']))->assertNotFound();
});

it('preserves leading spaces in a stored filename and path', function (): void {
    app()->instance('env', 'local');
    foreach ([' root/ photo.jpg', 'root/photo.jpg'] as $key => $path) {
        DB::table('filoquent_assetless')->insert([
            'id' => hash('sha256', (string) $key), 'route' => str_repeat('a', 64), 'owner' => (string) $key,
            'variant' => 'original', 'disk' => 'local', 'path' => $path, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }
    foreach ([' photo.jpg', ' root/ photo.jpg'] as $search) {
        $response = $this->get(route('filoquent.dashboard', ['q' => $search]))->assertOk();
        expect(array_column($response->viewData('assetless')->items(), 'path'))->toBe([' root/ photo.jpg']);
    }
});
