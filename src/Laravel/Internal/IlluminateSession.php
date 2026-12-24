<?php

declare(strict_types=1);

namespace SoleClaim\Laravel\Internal;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use SoleClaim\Internal\DatabaseSession;
use SoleClaim\Internal\Platform;
use SoleClaim\InvalidUsage;

/**
 * @internal Everything goes through Laravel's own connection, so DB::transaction(), DB::afterCommit() and DB::listen() see it,
 * and it is resolved on every call: it may have been purged, replaced or reconnected since the last one.
 */
final class IlluminateSession implements DatabaseSession
{
    use DetectsLostConnections;

    /**
     * @param \Closure(): Connection $resolve
     * @param \Closure(): mixed      $transactions the manager of transactions, which tells the one RefreshDatabase opens around a
     *                                             test from those of the user
     */
    public function __construct(private readonly \Closure $resolve, private readonly \Closure $transactions) {}

    public function platform(): Platform
    {
        return Platform::ofDriver(($this->resolve)()->getDriverName());
    }

    public function pdo(): \PDO
    {
        return $this->connection()->getPdo();
    }

    public function execute(string $sql, array $params): int
    {
        $connection = $this->connection();
        if ($connection->transactionLevel() === 0) {
            // If the connection were lost now, Laravel would repeat the statement in another one, outside the transaction.
            throw InvalidUsage::transactionUnknownToLaravel();
        }

        return max(0, $connection->affectingStatement($sql, $params));
    }

    public function select(string $sql, array $params): array
    {
        /** @var list<array<string, mixed>> */
        return $this->connection()->select($sql, $params, useReadPdo: false, fetchUsing: [\PDO::FETCH_ASSOC]);
    }

    public function depth(): int
    {
        $connection = $this->connection();
        $level = $connection->transactionLevel();

        // Laravel does not know of a BEGIN sent directly to PDO.
        return $level === 0 ? (int) $connection->getPdo()->inTransaction() : max(0, $level - $this->ofTheTest($connection));
    }

    public function begin(bool $readCommitted): void
    {
        $connection = $this->connection();
        if ($connection->transactionLevel() > 0) {
            $connection->beginTransaction(); // a savepoint inside the transaction of the test, with its isolation level

            return;
        }
        // Straight to PDO: a query of a listener would use up the level, which MySQL applies to the next transaction only.
        if ($readCommitted && $this->platform() === Platform::MySql) {
            try {
                $connection->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            } catch (\PDOException $e) {
                if (! $this->causedByLostConnection($e)) {
                    throw $e;
                }
                $connection->reconnect();
                $connection->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
        }
        $connection->beginTransaction();
        if ($readCommitted && $this->platform() === Platform::PostgreSql) {
            // PostgreSQL refuses to change it after the first query, and a listener may have sent one.
            $pdo = $connection->getPdo();
            $level = $pdo->query('SHOW transaction_isolation');
            if ($level === false || $level->fetchColumn() !== 'read committed') {
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
        }
    }

    public function commit(): void
    {
        $this->connection()->commit();
    }

    public function rollBack(int $depth): void
    {
        $connection = $this->connection();
        try {
            $connection->rollBack($depth + $this->ofTheTest($connection));
            if ($depth === 0 && $connection->transactionLevel() === 0 && $this->pdo()->inTransaction()) {
                $this->pdo()->rollBack(); // one that Laravel does not know
            }
        } catch (\PDOException $e) {
            // The server undoes the transactions of a connection that is gone.
            if (! $this->causedByLostConnection($e)) {
                throw $e;
            }
            $connection->disconnect(); // the first releases of Laravel 13 keep the dead PDO, which believes it is in a transaction
        }
    }

    public function startsFromNothing(): bool
    {
        return $this->ofTheTest($this->connection()) === 0;
    }

    /** @throws InvalidUsage */
    private function connection(): Connection
    {
        $connection = ($this->resolve)();
        $connection->reconnectIfMissingConnection();
        if ($connection->getPdo()->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw InvalidUsage::silentPdo();
        }

        return $connection;
    }

    /** @return int<0, 1> whether RefreshDatabase or DatabaseTransactions wrapped the test that is running in a transaction */
    private function ofTheTest(Connection $connection): int
    {
        $manager = ($this->transactions)();
        if (! $manager instanceof DatabaseTransactionsManager) {
            return 0;
        }
        // The manager sets apart the ones of the test, one per connection, always the first.
        $all = $manager->getPendingTransactions();
        $wrappers = $all->take($all->count() - $manager->callbackApplicableTransactions()->count());

        return (int) $wrappers->contains(static fn(DatabaseTransactionRecord $one): bool => $one->connection === $connection->getName());
    }
}
