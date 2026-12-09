<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Maintenance;

use ArtisanToolbox\Filoquent\Assets;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\ManagedManifest;
use ArtisanToolbox\Filoquent\Support\ManagedRemoval;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use ArtisanToolbox\Filoquent\Support\ManagedStorage;
use ArtisanToolbox\Filoquent\Support\PublicationGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/** @internal */
final readonly class Collector
{
    const int RequiredDays = 30;

    private const int LookupSize = 250;

    public function __construct(private Inventory $inventory, private ManagedStorage $storage) {}

    /** @return list<string> */
    public function partitions(ManagedScope $scope): array
    {
        return $this->inventory->partitions($scope);
    }

    /** @return array{examined: int, candidates: int, quarantined: int, pages: int, more: bool, errors: int} */
    public function scan(ManagedScope $scope, string $partition, int $maxPages, bool $apply, int $deadline): array
    {
        $counts = ['examined' => 0, 'candidates' => 0, 'quarantined' => 0, 'pages' => 0, 'more' => false, 'errors' => 0];
        $key = 'filoquent:scan:'.$scope->revision.':'.$partition;
        $lock = $apply ? Cache::lock($key.':lock', max(75, $deadline - time() + 35)) : null;

        if ($lock !== null && ! $lock->get()) {
            return $counts;
        }

        try {
            $this->requireWriter($scope);
            $saved = $apply ? Cache::get($key) : null;
            $day = CarbonImmutable::now('UTC')->toDateString();

            if (is_array($saved) && ($saved['complete'] ?? null) === $day) {
                return $counts;
            }

            $cursor = is_array($saved) && is_string($saved['cursor'] ?? null) ? $saved['cursor'] : null;

            try {
                foreach ($this->inventory->pages($scope, $partition, $cursor, $deadline) as $page) {
                    $counts['pages']++;
                    $counts['examined'] += count($page['keys']);
                    $result = $this->discover($scope, $page['keys'], $apply);
                    $counts['candidates'] += $result['candidates'];
                    $counts['quarantined'] += $result['quarantined'];
                    $counts['errors'] += $result['errors'];

                    if ($counts['errors'] !== 0) {
                        break;
                    }
                    $advanced = $page['cursor'] !== $cursor;

                    if ($apply && ($advanced || $page['complete'])) {
                        Cache::put($key, $page['complete'] ? ['complete' => $day] : ['cursor' => $page['cursor']], now()->addDays(14));
                    }
                    $cursor = $page['cursor'];

                    if ($page['complete']) {
                        break;
                    }

                    $counts['more'] = true;

                    if (($counts['pages'] >= $maxPages && $advanced) || time() >= $deadline) {
                        break;
                    }
                    $counts['more'] = false;
                }
            } catch (Throwable) {
                $counts['errors']++;
            }

            $this->log($scope, 'discovery', $counts);

            return $counts;
        } finally {
            $lock?->release();
        }
    }

    /**
     * @param  list<string>  $keys
     * @return array{candidates: int, quarantined: int, errors: int}
     */
    private function discover(ManagedScope $scope, array $keys, bool $apply): array
    {
        $byUpload = [];
        foreach ($keys as $key) {
            $upload = ManagedManifest::idFromKey($scope->prefix, $key);

            if ($upload !== null) {
                $byUpload[$upload][$key] = true;
            }
        }

        $counts = ['candidates' => 0, 'quarantined' => 0, 'errors' => 0];
        foreach (array_chunk($byUpload, self::LookupSize, preserve_keys: true) as $uploads) {
            $references = $scope->references(array_keys($uploads));
            $live = [];
            $unknown = [];
            foreach ($uploads as $upload => $paths) {
                foreach (array_keys($paths) as $path) {
                    $id = $this->id($scope, $path);

                    if ($this->references($references[$upload] ?? null, $path)) {
                        $live[] = $id;
                    } else {
                        $unknown[$id] = ['path' => $path, 'upload' => $upload];
                    }
                }
            }

            if ($apply) {
                foreach (array_chunk($live, self::LookupSize) as $restored) {
                    $this->query($scope)->whereIn('id', $restored)->delete();
                }
            }
            foreach (array_chunk($unknown, self::LookupSize, preserve_keys: true) as $potential) {
                $recorded = $this->query($scope)->whereIn('id', array_keys($potential))->pluck('id')->all();
                foreach (array_diff_key($potential, array_fill_keys($recorded, true)) as $id => $candidate) {
                    try {
                        $proof = $this->storage->proof($scope->disk, $candidate['path']);

                        if ($proof !== null) {
                            $counts['candidates']++;

                            if ($apply && $this->record($scope, $id, $candidate['upload'], $candidate['path'], $proof)) {
                                $counts['quarantined']++;
                            }
                        }
                    } catch (Throwable) {
                        $counts['errors']++;
                    }
                }
            }
        }

        return $counts;
    }

    private function record(ManagedScope $scope, string $id, string $upload, string $path, string $proof): bool
    {
        return $scope->connection->transaction(function () use ($scope, $id, $upload, $path, $proof): bool {
            PublicationGuard::take($scope, $upload);

            if ($this->query($scope)->where('id', $id)->exists()
                || $this->references($scope->references([$upload])[$upload] ?? null, $path)) {
                return false;
            }

            $now = CarbonImmutable::now('UTC');

            return $this->query($scope)->insert([
                'id' => $id,
                'route' => $scope->revision,
                'upload' => $upload,
                'disk' => $scope->disk,
                'path' => $path,
                'proof' => $proof,
                'first_absent_at' => $now->format('Y-m-d H:i:s'),
                'last_absent_on' => $now->toDateString(),
                'next_check_on' => $now->addDay()->toDateString(),
                'checks' => 1,
                'authorized' => false,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);
        });
    }

    /** @return array{checked: int, restored: int, errors: int} */
    public function verify(ManagedScope $scope, bool $apply, ?int $limit): array
    {
        $this->requireWriter($scope);
        $this->inventory->assertAvailable($scope);
        $today = CarbonImmutable::now('UTC')->toDateString();
        $counts = ['checked' => 0, 'restored' => 0, 'errors' => 0];
        $afterDate = null;
        $afterId = null;
        do {
            $size = $limit === null ? self::LookupSize : min(self::LookupSize, $limit - $counts['checked']);

            if ($size === 0 || CarbonImmutable::now('UTC')->toDateString() !== $today) {
                break;
            }

            $query = $this->query($scope)->where('next_check_on', '<=', $today);

            if ($afterDate !== null && $afterId !== null) {
                $query->where(function (Builder $query) use ($afterDate, $afterId): void {
                    $query->where('next_check_on', '>', $afterDate)
                        ->orWhere(fn (Builder $same): Builder => $same->where('next_check_on', $afterDate)->where('id', '>', $afterId));
                });
            }
            $rows = $query->oldest('next_check_on')->orderBy('id')->limit($size)->get();

            if ($rows->isEmpty()) {
                break;
            }

            $last = $rows->last();
            $afterDate = $last->next_check_on;
            $afterId = $last->id;
            $counts['checked'] += $rows->count();

            try {
                $ids = array_values($rows->pluck('id')->all());
                $counts['restored'] += $apply
                    ? $scope->connection->transaction(fn (): int => $this->verifyBatch($scope, $ids, $today, true))
                    : $this->verifyBatch($scope, $ids, $today, false);
            } catch (Throwable) {
                $counts['errors']++;
            }
        } while ($rows->count() === $size);

        $this->log($scope, 'daily verification', $counts);

        return $counts;
    }

    /** @param list<string> $ids */
    private function verifyBatch(ManagedScope $scope, array $ids, string $today, bool $apply): int
    {
        $query = $this->query($scope)->whereIn('id', $ids)->where('next_check_on', '<=', $today)->orderBy('id');
        $rows = ($apply ? $query->lockForUpdate() : $query)->get();
        $uploads = array_values($rows->pluck('upload')->unique()->all());
        $references = $scope->references($uploads);
        $now = CarbonImmutable::now('UTC');

        if ($now->toDateString() !== $today) {
            return 0;
        }

        $restored = [];
        $consecutive = [];
        $reset = [];
        $yesterday = $now->subDay()->toDateString();
        foreach ($rows as $row) {
            $this->assertCandidate($scope, $row);

            if ($this->references($references[$row->upload] ?? null, $row->path)) {
                $restored[] = $row->id;
            } elseif ($row->last_absent_on === $yesterday) {
                $consecutive[] = $row->id;
            } elseif ($row->last_absent_on !== $today) {
                $reset[] = $row->id;
            }
        }

        if ($apply) {
            $next = $now->addDay()->toDateString();

            if ($restored !== []) {
                $this->query($scope)->whereIn('id', $restored)->delete();
            }

            if ($consecutive !== []) {
                $this->query($scope)->whereIn('id', $consecutive)->where('last_absent_on', $yesterday)
                    ->increment('checks', 1, ['last_absent_on' => $today, 'next_check_on' => $next, 'updated_at' => $now->format('Y-m-d H:i:s')]);
            }

            if ($reset !== []) {
                $this->query($scope)->whereIn('id', $reset)->where('last_absent_on', '<', $today)->update([
                    'checks' => 1,
                    'first_absent_at' => $now->format('Y-m-d H:i:s'),
                    'last_absent_on' => $today,
                    'next_check_on' => $next,
                    'authorized' => false,
                    'updated_at' => $now->format('Y-m-d H:i:s'),
                ]);
            }
        }

        return count($restored);
    }

    /** @return array{checked: int, deleted: int, absent: int, errors: int} */
    public function prune(ManagedScope $scope, bool $apply, int $limit): array
    {
        $this->requireWriter($scope);
        $counts = ['checked' => 0, 'deleted' => 0, 'absent' => 0, 'errors' => 0];
        $rows = $this->due($scope, CarbonImmutable::now('UTC'))
            ->orderBy('checks')->oldest('first_absent_at')->orderBy('id')->limit($limit)->get();

        foreach ($rows as $row) {
            $counts['checked']++;

            if (! $apply) {
                continue;
            }

            try {
                $this->assertCandidate($scope, $row);

                if (! $this->authorize($scope, $row)) {
                    continue;
                }

                $result = $this->storage->delete($scope->disk, $row->path, $row->proof);

                if ($result !== ManagedRemoval::Unverified) {
                    $counts[$result === ManagedRemoval::Deleted ? 'deleted' : 'absent'] += $this->query($scope)->where('id', $row->id)->where('proof', $row->proof)
                        ->where('authorized', true)->delete();

                    continue;
                }

                $proof = $this->storage->proof($scope->disk, $row->path);

                if ($proof !== null && $proof !== $row->proof) {
                    $this->query($scope)->where('id', $row->id)->where('proof', $row->proof)->delete();
                }
                $counts['errors']++;
            } catch (Throwable) {
                $counts['errors']++;
            }
        }

        $this->log($scope, 'quarantine removal', $counts);

        return $counts;
    }

    private function authorize(ManagedScope $scope, stdClass $candidate): bool
    {
        return $scope->connection->transaction(function () use ($scope, $candidate): bool {
            PublicationGuard::take($scope, $candidate->upload);
            $scope->assertReadable(fresh: true);
            $now = CarbonImmutable::now('UTC');
            $row = $this->due($scope, $now)->where('id', $candidate->id)->lockForUpdate()->first();

            if ($row === null || $row->proof !== $candidate->proof || $row->path !== $candidate->path || $row->upload !== $candidate->upload) {
                return false;
            }
            $this->assertCandidate($scope, $row);

            if ($this->references($scope->references([$candidate->upload])[$candidate->upload] ?? null, $candidate->path)) {
                $this->query($scope)->where('id', $candidate->id)->delete();

                return false;
            }

            if (CarbonImmutable::now('UTC')->toDateString() !== $now->toDateString()) {
                return false;
            }

            $this->query($scope)->where('id', $candidate->id)->update(['authorized' => true, 'updated_at' => $now->format('Y-m-d H:i:s')]);

            return true;
        });
    }

    private function due(ManagedScope $scope, CarbonImmutable $now): Builder
    {
        return $this->query($scope)->where('last_absent_on', $now->toDateString())
            ->where('checks', '>=', self::RequiredDays)
            ->where('first_absent_at', '<=', $now->subDays(self::RequiredDays)->format('Y-m-d H:i:s'));
    }

    private function query(ManagedScope $scope): Builder
    {
        return $scope->connection->table('filoquent_quarantine')->useWritePdo()->where('route', $scope->revision);
    }

    private function requireWriter(ManagedScope $scope): void
    {
        throw_if($scope->connection->transactionLevel() !== 0, FiloquentException::class, 'Filoquent maintenance requires a writer outside a transaction.');
    }

    private function assertCandidate(ManagedScope $scope, stdClass $row): void
    {
        throw_unless(is_string($row->proof) && $row->proof !== '' && is_string($row->path) && is_string($row->upload)
            && $row->disk === $scope->disk && $row->id === $this->id($scope, $row->path)
            && ManagedManifest::idFromKey($scope->prefix, $row->path) === $row->upload,
            FiloquentException::class, 'The quarantine entry does not match its managed scope.');
    }

    private function id(ManagedScope $scope, string $path): string
    {
        return hash('sha256', $scope->revision."\0".$scope->disk."\0".$path);
    }

    private function references(?Assets $assets, string $path): bool
    {
        foreach ($assets?->all() ?? [] as $asset) {
            if (strcasecmp($asset->path, $path) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, bool|int> $counts */
    private function log(ManagedScope $scope, string $operation, array $counts): void
    {
        Log::log(($counts['errors'] ?? 0) > 0 ? 'warning' : 'info', 'Filoquent maintenance completed.', [
            'operation' => $operation,
            'route' => $scope->revision,
            'hash' => basename($scope->prefix),
            ...$counts,
        ]);
    }
}
