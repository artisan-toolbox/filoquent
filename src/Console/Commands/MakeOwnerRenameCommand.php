<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Console\Commands;

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\Eloquent\Model;

#[Description('Preview a Filoquent model or column rename and optionally write a migration')]
#[Signature('filoquent:make-owner-rename'.self::INPUT.' {--write : Write the reversible migration to database/migrations}')]
final class MakeOwnerRenameCommand extends OwnerRenameCommand
{
    protected function runRename(Model $model, array $alias): int
    {
        $this->line('Add this entry to filoquent.maintenance.aliases and keep it under version control:');
        $this->line('[');
        foreach ($alias as $key => $value) {
            $this->line("    '{$key}' => ".self::phpString($value).',');
        }
        $this->line('],');
        $from = $alias['from_column'];
        $to = $alias['to_column'];

        if ($from === $to) {
            $this->info('This model-only rename needs the alias declaration. The table and stored paths remain in place.');

            return self::SUCCESS;
        }

        $table = $model->getTable();
        throw_unless(preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?\z/', $table), FiloquentException::class, 'The migration requires a simple or schema-qualified table name.');
        $migration = 'rename_filoquent_'.$from.'_to_'.$to.'_on_'.str_replace('.', '_', $table);
        $this->line("Migration: {$migration}");

        if (! $this->option('write')) {
            $this->info('Preview complete. Pass --write to generate the migration.');

            return self::SUCCESS;
        }

        $directory = database_path('migrations');
        throw_unless(is_dir($directory) && glob($directory.'/*_'.$migration.'.php') === [], FiloquentException::class, 'The migrations directory must exist and must not already contain this rename.');
        $path = $directory.'/'.now()->format('Y_m_d_His').'_'.$migration.'.php';
        $connection = self::phpString($model->getConnection()->getName() ?? throw new FiloquentException('The writer connection requires a name.'));
        $source = <<<PHPFILE
            <?php

            declare(strict_types=1);

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::connection({$connection})->table('{$table}', function (Blueprint \$table): void {
                        \$table->renameFiloquentColumn('{$from}', '{$to}');
                    });
                }

                public function down(): void
                {
                    Schema::connection({$connection})->table('{$table}', function (Blueprint \$table): void {
                        \$table->renameFiloquentColumn('{$to}', '{$from}');
                    });
                }
            };

            PHPFILE;
        $stream = @fopen($path, 'xb');
        throw_unless(is_resource($stream), FiloquentException::class, 'The migration could not be created.');

        try {
            throw_unless(fwrite($stream, $source) === strlen($source), FiloquentException::class, 'The migration could not be written completely.');
        } finally {
            fclose($stream);
        }
        $this->info('Created '.$path);

        return self::SUCCESS;
    }

    private static function phpString(string $value): string
    {
        return "'".addcslashes($value, "'\\")."'";
    }
}
