<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Maintenance\Collector;
use ArtisanToolbox\Filoquent\Maintenance\ScopeFilter;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Description('Verify the daily absence of files in quarantine')]
#[Signature('filoquent:verify-quarantine
    {--apply : Record the daily verification}
    {--connection= : Limit verification to one writer connection}
    {--hash= : Limit verification to a model and column hash}
    {--limit= : Maximum candidates to verify per scope}')]
final class VerifyQuarantineCommand extends Command
{
    public function handle(ManagedScopes $routes, Collector $collector): int
    {
        $rawLimit = $this->option('limit');
        $limit = $rawLimit === null ? null : filter_var($rawLimit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $filter = ScopeFilter::from($this->input);

        if ($limit === false || $filter === null || ($limit === null && $this->input->hasParameterOption('--limit'))) {
            $this->error('Supply a valid limit, writer connection, and model column hash.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        Log::info('Filoquent daily quarantine verification started.', ['apply' => $apply]);
        $checked = $errors = 0;
        foreach ($routes->all() as $scope) {
            if (! $filter->matches($scope)) {
                continue;
            }

            try {
                $result = $collector->verify($scope, $apply, $limit);
                $checked += $result['checked'];
                $errors += $result['errors'];
            } catch (Throwable) {
                $errors++;
                Log::warning('Filoquent could not verify a quarantine route.', ['route' => $scope->revision]);
            }
        }

        $this->info(sprintf('%d quarantine entries checked%s.', $checked, $apply ? '' : ' in preview'));

        if ($errors > 0) {
            $this->warn('Some quarantine entries could not be verified. Check the maintenance log.');
        }

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
