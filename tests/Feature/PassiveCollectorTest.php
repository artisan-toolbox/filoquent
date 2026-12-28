<?php

declare(strict_types=1);

use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Maintenance\Inventory;
use ArtisanToolbox\Filoquent\Maintenance\ScanScopeJob;
use ArtisanToolbox\Filoquent\Management\MaintenanceSummary;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use ArtisanToolbox\Filoquent\Tests\Fixtures\GcDocument;
use ArtisanToolbox\Filoquent\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter;

beforeEach(function (): void {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('p', 32)),
        'filoquent.filesystem' => 'collector-test',
        'filoquent.maintenance.models' => [GcDocument::class],
        'filoquent.maintenance.signing_key' => 'collector-fixture-key-only',
        'cache.default' => 'array',
    ]);
    Storage::fake('collector-test');
    Artisan::call('migrate', ['--force' => true]);
    Schema::create('gc_documents', function (Blueprint $table): void {
        $table->id();
        $table->filoquent('attachment')->nullable();
        $table->softDeletes();
    });
});

it('discovers only owned orphaned files and keeps soft-deleted owners and unrelated neighbours', function (): void {
    $orphan = GcDocument::query()->create(['attachment' => __FILE__]);
    $lost = passiveCollectorPath($orphan);
    $softDeleted = GcDocument::query()->create(['attachment' => __FILE__]);
    $retained = passiveCollectorPath($softDeleted);
    $softDeleted->delete();
    $orphan->forceDelete();

    $foreign = dirname($lost).'/unrelated.txt';
    Storage::disk('collector-test')->put($foreign, 'foreign');

    expect(Artisan::call('filoquent:gc'))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(0)
        ->and(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->pluck('path')->all())->toBe([$lost]);
    Storage::disk('collector-test')->assertExists([$lost, $retained, $foreign]);
});

it('signs only a verified quarantine file on an authorized POST', function (): void {
    app()->instance('env', 'production');
    $this->travelTo(CarbonImmutable::parse('2026-01-01T02:30:00Z'));
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $path = passiveCollectorPath($owner);
    $owner->forceDelete();
    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0);
    $id = DB::table('filoquent_quarantine')->value('id');
    $url = route('filoquent.temporary-url', ['report' => 'quarantine', 'id' => $id, 'connection' => DB::getDefaultConnection()]);
    $token = str_repeat('t', 40);
    $disk = Storage::disk('collector-test');
    $disk->buildTemporaryUrlsUsing(function (string $key, DateTimeInterface $expires): string {
        return 'https://files.example.test/'.$key.'?signature=private&expires='.$expires->getTimestamp();
    });

    $this->withSession(['_token' => $token])->post($url, ['_token' => $token])->assertForbidden();
    Gate::define('viewFiloquent', static fn (?Authenticatable $user): bool => true);
    $this->post($url)->assertStatus(419);
    $this->get(route('filoquent.dashboard'))->assertOk()
        ->assertSee('Temporary link (5 min)')
        ->assertSee(GcDocument::class.'::attachment')->assertSee($url)->assertDontSee('signature=private');
    $this->post($url, ['_token' => $token, 'disk' => 'other', 'path' => 'other.txt'])
        ->assertStatus(303)
        ->assertRedirect('https://files.example.test/'.$path.'?signature=private&expires='.now()->addMinutes(5)->timestamp)
        ->assertHeaderContains('Cache-Control', 'no-store');

    $disk->put($path, 'replaced');
    $this->post($url, ['_token' => $token])->assertStatus(409)->assertHeaderMissing('Location');
    $disk->delete($path);
    $this->post($url, ['_token' => $token])->assertStatus(409);
    DB::table('filoquent_quarantine')->where('id', $id)->delete();
    $this->post($url, ['_token' => $token])->assertNotFound();
});

it('opens a restored file only while the missing finding matches the current owner variant', function (): void {
    app()->instance('env', 'local');
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $path = passiveCollectorPath($owner);
    $disk = Storage::disk('collector-test');
    $disk->delete($path);
    expect(Artisan::call('filoquent:health', ['--apply' => true]))->toBe(1);
    $id = DB::table('filoquent_assetless')->value('id');
    $url = route('filoquent.temporary-url', ['report' => 'assetless', 'id' => $id, 'connection' => DB::getDefaultConnection()]);
    $this->get(route('filoquent.dashboard'))->assertOk()
        ->assertSee('Check for restored file')
        ->assertSee(GcDocument::class.'::attachment')->assertSee($url)->assertDontSee('expiration=');
    $this->withSession(['_token' => str_repeat('t', 40)]);
    $this->post($url, ['_token' => csrf_token()])->assertStatus(409)->assertHeaderMissing('Location');

    $disk->put($path, 'restored');
    $this->post($url, ['_token' => csrf_token()])->assertStatus(303)->assertRedirectContains($path)->assertHeaderContains('Cache-Control', 'no-store');
    $disk->buildTemporaryUrlsUsing(function (): never {
        throw new RuntimeException('private signature');
    });
    $this->post($url, ['_token' => csrf_token()])->assertStatus(409)->assertDontSee('private signature')->assertHeaderMissing('Location');
    Storage::set('collector-test', Storage::createLocalDriver($disk->getConfig()));
    $this->post($url, ['_token' => csrf_token()])->assertStatus(409)->assertHeaderMissing('Location');

    Storage::fake('collector-test');
    Storage::disk('collector-test')->put($path, 'restored');
    DB::table('gc_documents')->where('id', $owner->getKey())->update(['attachment' => null]);
    $this->post($url, ['_token' => csrf_token()])->assertStatus(409)->assertHeaderMissing('Location');
});

it('restarts the streak after a missed date and counts a retry only once', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-01-01T02:30:00Z'));
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $owner->forceDelete();

    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and((int) DB::table('filoquent_quarantine')->value('checks'))->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-01-02T02:30:00Z'));
    expect(Artisan::call('filoquent:verify-quarantine'))->toBe(0)
        ->and((int) DB::table('filoquent_quarantine')->value('checks'))->toBe(1)
        ->and(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0)
        ->and(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0)
        ->and((int) DB::table('filoquent_quarantine')->value('checks'))->toBe(2);

    $this->travelTo(CarbonImmutable::parse('2026-01-04T02:30:00Z'));
    expect(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0)
        ->and((int) DB::table('filoquent_quarantine')->value('checks'))->toBe(1)
        ->and(DB::table('filoquent_quarantine')->value('last_absent_on'))->toBe('2026-01-04');
});

it('clears a missing-path observation when the exact reference returns', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-01-01T02:30:00Z'));
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $reference = $owner->getRawOriginal('attachment');
    $path = passiveCollectorPath($owner);
    $owner->forceDelete();
    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(1);

    DB::table('gc_documents')->insert(['attachment' => $reference, 'deleted_at' => '2026-01-01 03:00:00']);
    $this->travelTo(CarbonImmutable::parse('2026-01-02T02:30:00Z'));
    expect(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(0);
    Storage::disk('collector-test')->assertExists($path);
});

it('requires consecutive dates and elapsed retention and deletes only the proven file', function (): void {
    $start = CarbonImmutable::parse('2026-01-01T02:30:00Z');
    $this->travelTo($start);
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $path = passiveCollectorPath($owner);
    $owner->forceDelete();
    $foreign = dirname($path).'/unrelated.txt';
    Storage::disk('collector-test')->put($foreign, 'foreign');

    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0);
    for ($day = 1; $day < 30; $day++) {
        $this->travelTo($start->addDays($day));
        expect(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0);
    }
    expect((int) DB::table('filoquent_quarantine')->value('checks'))->toBe(30)
        ->and(Artisan::call('filoquent:prune', ['--apply' => true]))->toBe(0);
    Storage::disk('collector-test')->assertExists($path);

    $this->travelTo($start->addDays(30));
    expect(Artisan::call('filoquent:prune', ['--apply' => true]))->toBe(0);
    Storage::disk('collector-test')->assertExists($path);

    expect(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0)
        ->and(Artisan::call('filoquent:prune'))->toBe(0);
    Storage::disk('collector-test')->assertExists($path);

    expect(Artisan::call('filoquent:prune', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(0);
    Storage::disk('collector-test')->assertMissing($path);
    Storage::disk('collector-test')->assertExists($foreign);
});

it('protects a due file referenced through a historical name for the same disk', function (): void {
    $start = CarbonImmutable::parse('2026-01-01T02:30:00Z');
    $this->travelTo($start);
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $path = passiveCollectorPath($owner);
    $reference = $owner->getRawOriginal('attachment');
    throw_unless(is_string($reference), RuntimeException::class, 'The fixture model lacks a file reference.');
    $owner->forceDelete();

    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->pluck('path')->all())->toBe([$path]);
    agePassiveCollectorCandidates($this, $start);

    Storage::set('collector-historical', Storage::disk('collector-test'));
    DB::table('gc_documents')->insert(['attachment' => str_replace('"collector-test"', '"collector-historical"', $reference)]);
    Storage::disk('collector-historical')->assertExists($path);

    expect(Artisan::call('filoquent:prune', ['--apply' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('0 files removed')
        ->and(DB::table('filoquent_quarantine')->count())->toBe(0);
    Storage::disk('collector-test')->assertExists($path);
});

it('excludes a file that vanished before removal from the emailed deletion count', function (): void {
    $start = CarbonImmutable::parse('2026-01-01T02:30:00Z');
    $this->travelTo($start);
    $first = GcDocument::query()->create(['attachment' => __FILE__]);
    $second = GcDocument::query()->create(['attachment' => __FILE__]);
    $removed = passiveCollectorPath($first);
    $alreadyAbsent = passiveCollectorPath($second);
    $first->forceDelete();
    $second->forceDelete();

    expect(Artisan::call('filoquent:gc', ['--apply' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(2);
    agePassiveCollectorCandidates($this, $start);

    Storage::disk('collector-test')->delete($alreadyAbsent);
    config(['filoquent.maintenance.recipients' => ['ops@example.test']]);
    $log = Log::spy();
    Mail::fake();

    expect(Artisan::call('filoquent:prune', ['--apply' => true, '--notify' => true]))->toBe(0)
        ->and(DB::table('filoquent_quarantine')->count())->toBe(0);
    Mail::assertSent(MaintenanceSummary::class, static fn (MaintenanceSummary $mail): bool => $mail->hasTo('ops@example.test')
        && ($mail->counts['checked'] ?? null) === 2 && ($mail->counts['deleted'] ?? null) === 1);
    $log->shouldHaveReceived('log')->with('info', 'Filoquent maintenance completed.', Mockery::on(
        static fn (array $context): bool => ($context['operation'] ?? null) === 'quarantine removal'
            && ($context['deleted'] ?? null) === 1 && ($context['absent'] ?? null) === 1,
    ))->once();
    Storage::disk('collector-test')->assertMissing([$removed, $alreadyAbsent]);
});

it('keeps the local directory checkpoint when a job window has expired', function (): void {
    $owner = GcDocument::query()->create(['attachment' => __FILE__]);
    $withoutDirectory = '00000000-0000-4000-8000-000000000000';
    $scope = resolve(ManagedScopes::class)->all()[0];
    $inventory = resolve(Inventory::class);

    $expired = iterator_to_array($inventory->pages($scope, '', $withoutDirectory, time() - 1));
    $resumed = iterator_to_array($inventory->pages($scope, '', $withoutDirectory, time() + 30));

    expect($expired)->toBe([['keys' => [], 'cursor' => $withoutDirectory, 'complete' => false]])
        ->and($resumed[0]['keys'])->toContain(passiveCollectorPath($owner))
        ->and($resumed[0]['complete'])->toBeTrue();
});

it('resumes a rejected S3 continuation token at the last completed key', function (): void {
    $root = 'bucket-root/assets/'.sha1(GcDocument::class.'::attachment');
    $first = $root.'/a0000000-0000-4000-8000-000000000000/photo.jpg';
    $second = $root.'/a0000001-0000-4000-8000-000000000000/photo.jpg';
    $client = new class($first, $second)
    {
        /** @var list<array<string, mixed>> */
        public array $requests = [];

        public function __construct(private readonly string $first, private readonly string $second) {}

        /** @param array<string, mixed> $request */
        public function listObjectsV2(array $request): object
        {
            $this->requests[] = $request;

            throw_if(isset($request['ContinuationToken']), new class extends RuntimeException
            {
                public function getAwsErrorCode(): string
                {
                    return 'InvalidArgument';
                }
            });

            $initial = ! isset($request['StartAfter']);

            return new class($initial ? $this->first : $this->second, $initial)
            {
                public function __construct(private readonly string $key, private readonly bool $initial) {}

                /** @return array<string, mixed> */
                public function toArray(): array
                {
                    return ['Contents' => [['Key' => $this->key]], 'IsTruncated' => $this->initial, 'NextContinuationToken' => $this->initial ? 'opaque-token' : null];
                }
            };
        }
    };
    $disk = Mockery::mock(AwsS3V3Adapter::class);
    $disk->shouldReceive('getConfig')->andReturn(['driver' => 's3', 'bucket' => 'test-bucket', 'root' => 'bucket-root']);
    $disk->shouldReceive('getAdapter')->andReturn(Mockery::mock(FilesystemAdapter::class));
    $disk->shouldReceive('getClient')->andReturn($client);
    $disk->shouldReceive('path')->andReturnUsing(static fn (string $path): string => 'bucket-root/'.$path);
    Storage::set('collector-test', $disk);
    $scope = resolve(ManagedScopes::class)->all()[0];
    $inventory = resolve(Inventory::class);
    $firstPage = $inventory->pages($scope, 'a', null)->current();
    $secondPage = $inventory->pages($scope, 'a', $firstPage['cursor'])->current();

    expect($firstPage)->toMatchArray(['keys' => [substr($first, 12)], 'complete' => false])
        ->and($secondPage)->toBe(['keys' => [substr($second, 12)], 'cursor' => null, 'complete' => true])
        ->and($client->requests)->toBe([
            ['Bucket' => 'test-bucket', 'Prefix' => $root.'/a', 'MaxKeys' => 1000],
            ['Bucket' => 'test-bucket', 'Prefix' => $root.'/a', 'MaxKeys' => 1000, 'ContinuationToken' => 'opaque-token'],
            ['Bucket' => 'test-bucket', 'Prefix' => $root.'/a', 'MaxKeys' => 1000, 'StartAfter' => $first],
        ]);

    config(['queue.default' => 'database']);
    Queue::fake();
    expect(Artisan::call('filoquent:gc', ['--apply' => true, '--queue' => true, '--minutes' => 5]))->toBe(0);
    Queue::assertPushed(ScanScopeJob::class, 16);
    Queue::assertPushedOn('filoquent', ScanScopeJob::class);
});

function passiveCollectorPath(GcDocument $owner): string
{
    $assets = $owner->getAttribute('attachment');
    $asset = $assets instanceof Assets ? $assets->default() : null;

    return $asset->path ?? throw new RuntimeException('The fixture model lacks its uploaded file.');
}

function agePassiveCollectorCandidates(TestCase $test, CarbonImmutable $start): void
{
    for ($day = 1; $day <= 30; $day++) {
        $test->travelTo($start->addDays($day));
        expect(Artisan::call('filoquent:verify-quarantine', ['--apply' => true]))->toBe(0);
    }
}
