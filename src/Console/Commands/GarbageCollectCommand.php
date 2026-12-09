<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Maintenance\Collector;
use ArtisanToolbox\Filoquent\Maintenance\ScanScopeJob;
use ArtisanToolbox\Filoquent\Maintenance\ScopeFilter;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Description('Discover orphaned files in managed storage')]
#[Signature('filoquent:gc
    {--apply : Record verified quarantine candidates}
    {--connection= : Limit the scan to one writer connection}
    {--hash= : Limit the scan to a model and column hash}
    {--pages=100 : Maximum listing pages per job or inline partition}
    {--queue : Process each storage partition on the queue}
    {--minutes=360 : Maximum total duration of the queued run}')]
final class GarbageCollectCommand extends Command
{
    public function handle(ManagedScopes $routes, Collector $collector): int
    {
        $pages = filter_var($this->option('pages'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $minutes = filter_var($this->option('minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]);
        $filter = ScopeFilter::from($this->input);
        $apply = (bool) $this->option('apply');
        $queue = (bool) $this->option('queue');

        if ($pages === false || $minutes === false || ($queue && ! $apply) || ($queue && config('queue.default') === 'sync') || $filter === null) {
            $this->error('Supply valid limits, a writer connection, and a model column hash. Queued discovery requires --apply and an asynchronous queue.');

            return self::INVALID;
        }

        Log::info('Filoquent discovery started.', ['queued' => $queue, 'apply' => $apply]);
        $errors = 0;
        $count = 0;
        $scheduled = 0;
        $deadline = time() + $minutes * 60;
        foreach ($routes->all() as $scope) {
            if (! $filter->matches($scope)) {
                continue;
            }

            try {
                foreach ($collector->partitions($scope) as $partition) {
                    if ($queue) {
                        dispatch(new ScanScopeJob($scope->revision, $partition, $pages, $deadline));
                        $scheduled++;

                        continue;
                    }

                    $result = $collector->scan($scope, $partition, $pages, $apply, $deadline);
                    $count += $result[$apply ? 'quarantined' : 'candidates'];
                    $errors += $result['errors'];
                }
            } catch (Throwable) {
                $errors++;
                Log::warning('Filoquent discovery could not check a route.', ['route' => $scope->revision]);
            }
        }

        if ($queue) {
            Log::info('Filoquent discovery dispatch completed.', ['scheduled' => $scheduled, 'errors' => $errors]);
        }

        $this->info($queue ? sprintf('Scheduled %d storage partitions.', $scheduled) : sprintf('%d %s.', $count, $apply ? 'quarantined' : 'candidates found in preview'));

        if ($errors > 0) {
            $this->warn('Some storage work could not be verified. Check the maintenance log.');
        }

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
