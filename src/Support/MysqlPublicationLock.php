<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

/** @internal */
final class MysqlPublicationLock
{
    private bool $released = false;

    public function __construct(private readonly PDO $pdo, private readonly string $key) {}

    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;

        try {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$this->key]);
        } catch (Throwable) {
            rescue(static fn () => Log::warning('Filoquent could not release a MySQL publication lock.'), report: false);
        }
    }

    public function __destruct()
    {
        // A prior transaction callback can throw after the worker has committed or rolled back.
        $this->release();
    }
}
