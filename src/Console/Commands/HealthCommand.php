<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Management\AssetlessInspector;
use ArtisanToolbox\Filoquent\Management\SummaryMail;
use ArtisanToolbox\Filoquent\Support\ManagedScope;
use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Description('Check whether files referenced by discovered Eloquent owners exist')]
#[Signature('filoquent:health
    {--apply : Record and clear assetless findings}
    {--issues : Check existing findings instead of scanning owner rows}
    {--notify : Send a summary to the configured recipients after applying}
    {--scope= : Restrict the scan to this discovered route revision}
    {--connection= : Restrict the scan to this writer connection}
    {--limit= : Maximum owner rows or findings per route}
    {--after= : Resume after this cursor for the selected route}
    {--through= : Keep this upper bound when resuming the selected route}')]
final class HealthCommand extends Command
{
    public function handle(ManagedScopes $scopes, AssetlessInspector $inspector, SummaryMail $mail): int
    {
        $limitOption = $this->option('limit');
        $limit = $limitOption === null ? null : filter_var($limitOption, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        $scope = $this->option('scope');
        $connection = $this->option('connection');
        $after = $this->option('after');
        $through = $this->option('through');
        $apply = (bool) $this->option('apply');
        $issues = (bool) $this->option('issues');
        $notify = (bool) $this->option('notify');

        if ($limit === false || ($notify && ! $apply) || ! $this->validOptions($scope, $connection, $after, $through, $issues)) {
            $this->error('Supply a valid route and writer connection, use a limit from 1 to 10000, and select --apply with --notify.');

            return self::INVALID;
        }

        try {
            Log::info('Filoquent asset health check started.', ['apply' => $apply, 'issues_only' => $issues]);
        } catch (Throwable) {
            $this->error('Could not log the asset health check start. No maintenance work ran.');

            return self::FAILURE;
        }

        $counts = ['owners' => 0, 'checked' => 0, 'missing' => 0, 'acknowledged' => 0, 'restored' => 0, 'errors' => 0];
        $matched = false;
        $seen = [];

        try {
            foreach ($scopes->all() as $route) {
                if (($scope !== null && $scope !== $route->revision)
                    || ($connection !== null && $connection !== $route->connection->getName())) {
                    continue;
                }

                $identity = $issues ? $route->revision : implode("\0", [$route->connection->getName(), $route->table, $route->column]);

                if (isset($seen[$identity])) {
                    continue;
                }

                $seen[$identity] = true;
                $matched = true;

                try {
                    $this->inspect($inspector, $route, $after, $through, $limit, $apply, $issues, $counts);
                } catch (Throwable) {
                    $counts['errors']++;
                    $this->error('Route '.$route->revision.' could not be checked.');
                }
            }

            if (! $matched && ($scope !== null || $connection !== null)) {
                $this->error('The selected route or writer connection has no discovered file attributes.');
                $counts['errors']++;
            }

            if ($notify) {
                $mail->send($counts);
            }
        } catch (Throwable) {
            $counts['errors']++;
            $this->error('The asset health check could not finish.');
        }

        $this->line('Checked '.$counts['checked'].' file references. Missing '.$counts['missing']
            .'. Acknowledged '.$counts['acknowledged'].'. Restored or unlinked '.$counts['restored'].'. Inconclusive '.$counts['errors'].'.');

        try {
            if ($counts['missing'] + $counts['errors'] > 0) {
                Log::warning('Filoquent asset health check found missing files or inconclusive results.', $counts);
            } else {
                Log::info('Filoquent asset health check completed.', $counts);
            }
        } catch (Throwable) {
            $this->error('Could not log the asset health check result.');

            return self::FAILURE;
        }

        return $counts['missing'] + $counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @phpstan-assert-if-true =string|null $after
     * @phpstan-assert-if-true =string|null $through
     */
    private function validOptions(mixed $scope, mixed $connection, mixed $after, mixed $through, bool $issues): bool
    {
        if (($scope !== null && (! is_string($scope) || ! preg_match('/\A[0-9a-f]{64}\z/', $scope)))
            || ($connection !== null && (! is_string($connection) || $connection === '' || str_ends_with($connection, '::read')))) {
            return false;
        }

        foreach ([$after, $through] as $cursor) {
            if ($cursor !== null && ($scope === null || ! is_string($cursor) || $cursor === '' || strlen($cursor) > 4096
                || ($issues && ! preg_match('/\A[0-9a-f]{64}\z/', $cursor)))) {
                return false;
            }
        }

        return true;
    }

    /** @param array{owners: int, checked: int, missing: int, acknowledged: int, restored: int, errors: int} $counts */
    private function inspect(AssetlessInspector $inspector, ManagedScope $scope, ?string $after, ?string $through, ?int $limit, bool $apply, bool $issues, array &$counts): void
    {
        $remaining = $limit;
        do {
            $size = $remaining === null ? 250 : min($remaining, 250);
            $page = $issues ? $inspector->revisit($scope, $after, $through, $size, $apply) : $inspector->scan($scope, $after, $through, $size, $apply);
            foreach ($page['counts'] as $key => $count) {
                $counts[$key] += $count;
            }

            $after = $page['cursor'];
            $through = $page['through'];

            if ($remaining !== null) {
                $remaining -= $size;
            }
        } while (! $page['complete'] && $remaining !== 0);

        if (! $page['complete']) {
            $position = json_encode(['route' => $scope->revision, 'after' => $after, 'through' => $through], JSON_THROW_ON_ERROR | JSON_HEX_TAG);
            $this->line('Resume the partial scan at '.$position);
        }
    }
}
