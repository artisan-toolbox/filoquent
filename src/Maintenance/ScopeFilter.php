<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Maintenance;

use ArtisanToolbox\Filoquent\Support\ManagedScope;
use Symfony\Component\Console\Input\InputInterface;

/** @internal */
final readonly class ScopeFilter
{
    private function __construct(private ?string $connection, private ?string $hash) {}

    public static function from(InputInterface $input): ?self
    {
        $connection = $input->getOption('connection');
        $hash = $input->getOption('hash');

        if (($connection === null && $input->hasParameterOption('--connection'))
            || ($hash === null && $input->hasParameterOption('--hash'))
            || ($connection !== null && (! is_string($connection) || $connection === '' || str_ends_with($connection, '::read')))
            || ($hash !== null && (! is_string($hash) || preg_match('/\A[0-9a-f]{40}\z/', $hash) !== 1))) {
            return null;
        }

        return new self($connection, $hash);
    }

    public function matches(ManagedScope $scope): bool
    {
        return ($this->connection === null || $scope->connection->getName() === $this->connection)
            && ($this->hash === null || basename($scope->prefix) === $this->hash);
    }
}
