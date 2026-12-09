<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Casts\AsFile;
use ArtisanToolbox\Filoquent\Concerns\HasFiloquent;
use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use ArtisanToolbox\Filoquent\Support\Persistence;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** @internal */
abstract class OwnerRenameCommand extends Command
{
    protected const string INPUT = '
        {from-model : Historical fully qualified Eloquent model name}
        {from-column : Historical Filoquent column}
        {to-model : Current fully qualified Eloquent model name}
        {to-column : Current Filoquent column}
        {--connection= : Expected writer connection}
        {--disk= : Physical disk being verified}
        {--base-path= : Base path that contains the historical hash}';

    final public function handle(): int
    {
        try {
            $from = ltrim($this->requiredArgument('from-model'), '\\');
            $to = ltrim($this->requiredArgument('to-model'), '\\');
            $old = $this->requiredArgument('from-column');
            $new = $this->requiredArgument('to-column');
            throw_unless(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $from) && is_subclass_of($to, Model::class), FiloquentException::class, 'Provide a historical class name and an available destination Eloquent model.');
            foreach ([$old, $new] as $column) {
                throw_unless(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $column), FiloquentException::class, 'Provide simple SQL column identifiers.');
            }
            throw_if($from === $to && $old === $new, FiloquentException::class, 'The declared owner and column are unchanged.');

            $model = new $to;
            throw_unless(in_array(HasFiloquent::class, class_uses_recursive($model), true) && in_array($new, Persistence::columns($model), true), FiloquentException::class, 'The destination model must declare the target Filoquent column.');
            $connection = $model->getConnection();
            throw_if($this->option('connection') !== null && $connection->getName() !== $this->option('connection'), FiloquentException::class, 'The selected writer differs from the destination model connection.');

            $sourceDisk = null;

            if (is_subclass_of($from, Model::class)) {
                $source = new $from;
                throw_unless($source->getConnection()->getName() === $connection->getName()
                    && $source->getTable() === $model->getTable(), FiloquentException::class, 'This rename requires the original writer and table.');
                $sourceDisk = AsFile::diskFor($source, $old);
            }
            $defaultDisk = config('filoquent.filesystem') ?? config('filesystems.default');
            $disk = $this->option('disk') ?? $sourceDisk ?? $defaultDisk;
            $base = $this->option('base-path') ?? config('filoquent.base_path');
            throw_unless(is_string($disk) && $disk !== '' && is_string($base) && $base !== '', FiloquentException::class, 'The rename requires a disk and a base path.');
            $alias = ['from_model' => $from, 'from_column' => $old, 'to_model' => $to, 'to_column' => $new, 'disk' => $disk, 'base_path' => $base];
            $this->line('Original prefix: '.$disk.' / '.$base.'/'.Persistence::routeHash($from, $old));
            $this->line('Destination writer: '.$connection->getName().' / '.$model->getTable().'.'.$new);
            $this->line('Current prefix: '.(AsFile::diskFor($model, $new) ?? $defaultDisk).' / '.config('filoquent.base_path').'/'.Persistence::routeHash($to, $new));

            return $this->runRename($model, $alias);
        } catch (Throwable $failure) {
            $this->error($failure instanceof FiloquentException ? $failure->getMessage() : 'Unable to verify the rename against the configured writer and storage scope.');

            return self::FAILURE;
        }
    }

    private function requiredArgument(string $name): string
    {
        $argument = $this->argument($name);
        throw_unless(is_string($argument) && $argument !== '', FiloquentException::class, "Provide the {$name} argument.");

        return $argument;
    }

    /** @param array{from_model: string, from_column: string, to_model: string, to_column: string, disk: string, base_path: string} $alias */
    abstract protected function runRename(Model $model, array $alias): int;
}
