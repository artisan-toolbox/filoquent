<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Maintenance\Collector;
use ArtisanToolbox\Filoquent\Maintenance\ScopeFilter;
use ArtisanToolbox\Filoquent\Management\SummaryMail;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Description('Remove exact files after consecutive daily confirmation')]
#[Signature('filoquent:prune
    {--apply : Authorize and delete qualifying files}
    {--connection= : Limit removal to one writer connection}
    {--hash= : Limit removal to a model and column hash}
    {--limit=1000 : Maximum due candidates per scope}
    {--notify : Send the applied result to configured maintenance recipients}')]
final class PruneCommand extends Command
{
    public function handle(ManagedScopes $routes, Collector $collector, SummaryMail $mail): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        $filter = ScopeFilter::from($this->input);
        $apply = (bool) $this->option('apply');
        $notify = (bool) $this->option('notify');

        if ($limit === false || ($notify && ! $apply) || $filter === null) {
            $this->error('Supply a valid limit, writer connection, and model column hash. Notifications require --apply.');

            return self::INVALID;
        }

        Log::info('Filoquent quarantine removal started.', ['apply' => $apply]);
        $checked = $deleted = $errors = 0;
        foreach ($routes->all() as $scope) {
            if (! $filter->matches($scope)) {
                continue;
            }

            try {
                $result = $collector->prune($scope, $apply, $limit);
                $checked += $result['checked'];
                $deleted += $result['deleted'];
                $errors += $result['errors'];
            } catch (Throwable) {
                $errors++;
                Log::warning('Filoquent could not prune a quarantine route.', ['route' => $scope->revision]);
            }
        }

        if ($notify) {
            try {
                $errors += $mail->send(['deleted' => $deleted, 'checked' => $checked, 'errors' => $errors]) ? 0 : 1;
            } catch (Throwable) {
                $errors++;
                Log::warning('Filoquent could not send the quarantine summary.');
            }
        }

        $this->info(sprintf('%d qualifying quarantine entries checked, %d files removed%s.', $checked, $deleted, $apply ? '' : ' in preview'));

        if ($errors > 0) {
            $this->warn('Some work could not be completed. Check the maintenance log.');
        }

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
