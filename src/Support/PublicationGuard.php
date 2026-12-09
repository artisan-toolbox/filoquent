<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use ArtisanToolbox\Filoquent\Exceptions\FiloquentException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;

/** @internal */
final class PublicationGuard
{
    public static function take(ManagedScope|Connection $scopeOrConnection, string $id, ?string $ownerTable = null, ?string $primaryKey = null): void
    {
        $collector = $scopeOrConnection instanceof ManagedScope;

        if ($collector) {
            $connection = $scopeOrConnection->connection;
            $ownerTable = $scopeOrConnection->table;
            $primaryKey = $scopeOrConnection->primaryKey;
        } else {
            $connection = $scopeOrConnection;
        }
        throw_unless($connection->transactionLevel() > 0, FiloquentException::class, 'Publication requires a writer transaction.');

        $key = 'filoquent:'.hash('sha1', $connection->getDatabaseName()."\0".$id);
        $acquired = match ($connection->getDriverName()) {
            'pgsql' => self::postgres($connection, $key, $collector),
            'mysql', 'mariadb' => self::mysql($connection, $key),
            'sqlite' => self::sqlite($connection, $ownerTable, $primaryKey),
            default => ! $collector,
        };
        throw_unless($acquired, FiloquentException::class, 'The upload is busy or this writer cannot fence publication.');
    }

    private static function postgres(Connection $connection, string $key, bool $collector): bool
    {
        if ($collector) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $result = $connection->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$key], false);

        return in_array($result, [true, 't', '1', 1], true);
    }

    private static function mysql(Connection $connection, string $key): bool
    {
        $manager = resolve('db.transactions');
        $record = $manager->getPendingTransactions()->last(static fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection->getName()
            && $transaction->level === $connection->transactionLevel());
        throw_unless($record instanceof DatabaseTransactionRecord, FiloquentException::class, 'The selected writer has no tracked transaction.');

        $pdo = $connection->getPdo();
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$key]);

        if ((string) $statement->fetchColumn() !== '1') {
            return false;
        }

        $lock = new MysqlPublicationLock($pdo, $key);
        $record->addCallback($lock->release(...));
        $record->addCallbackForRollback($lock->release(...));

        return true;
    }

    private static function sqlite(Connection $connection, ?string $table, ?string $primaryKey): bool
    {
        throw_if($table === null || $primaryKey === null, FiloquentException::class, 'SQLite publication requires the owner table and primary key.');

        $grammar = $connection->getQueryGrammar();
        $wrapped = $grammar->wrap($primaryKey);

        // SQLite acquires its writer lock for this statement without changing any owner rows.
        $connection->statement('UPDATE '.$grammar->wrapTable($table).' SET '.$wrapped.' = '.$wrapped.' WHERE 0');

        return true;
    }
}
