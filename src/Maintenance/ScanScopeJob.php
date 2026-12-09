<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Maintenance;

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @internal */
#[Timeout(60)]
#[Tries(3)]
final class ScanScopeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $route,
        public readonly string $partition,
        public readonly int $pages,
        public readonly int $deadline,
    ) {
        $queue = config('filoquent.maintenance.queue', 'filoquent');
        $this->onQueue(is_string($queue) && $queue !== '' ? $queue : 'filoquent');
    }

    public function handle(ManagedScopes $scopes, Collector $collector): void
    {
        if (time() >= $this->deadline) {
            return;
        }

        $scope = $scopes->find($this->route);

        if ($scope === null) {
            Log::warning('Filoquent discovery skipped a stale or unavailable route.', ['route' => $this->route]);

            return;
        }

        try {
            $counts = $collector->scan($scope, $this->partition, $this->pages, true, min(time() + 40, $this->deadline));
        } catch (Throwable) {
            Log::warning('Filoquent discovery could not check a route.', ['route' => $this->route]);

            throw new FiloquentException('Filoquent discovery could not check a route.');
        }

        throw_if($counts['errors'] > 0, FiloquentException::class, 'Filoquent discovery could not complete the current page.');

        if ($counts['more'] && time() < $this->deadline) {
            dispatch(new self($this->route, $this->partition, $this->pages, $this->deadline));
        }
    }
}
