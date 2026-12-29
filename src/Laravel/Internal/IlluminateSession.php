<?php

declare(strict_types=1);

namespace SoleClaim\Laravel\Internal;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Events\TransactionCommitting;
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
        if ($level > 0) {
            return max(0, $level - $this->ofTheTest($connection));
        }

        // Laravel does not know of a BEGIN sent directly to PDO.
        return (int) ($connection->getPdo()->inTransaction() && $this->isAlive($connection));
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
            if ($this->value($pdo, 'SHOW transaction_isolation') !== 'read committed') {
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
        }
    }

    public function commit(): void
    {
        $connection = $this->connection();
        $level = $connection->transactionLevel();
        if ($level === 0) {
            throw InvalidUsage::transactionEndedByWrite(); // Laravel would send nothing, and say nothing
        }
        if ($level > 1) {
            $connection->commit(); // inside the transaction of a test

            return;
        }

        // The listeners of the application run inside the transaction. If one of them hides an error that undid it, the
        // COMMIT saves nothing and does not complain.
        $pdo = $connection->getPdo();
        $id = '';
        if ($this->platform() === Platform::MySql) {
            $pdo->exec('DO 1'); // PDO learns from any answer whether there is still a transaction
            if (! $pdo->inTransaction()) {
                throw InvalidUsage::transactionUndoneBeforeCommit();
            }
        } else {
            try {
                $id = $this->value($pdo, 'SELECT pg_current_xact_id()');
            } catch (\PDOException $e) {
                throw $e->getCode() === '25P02' ? InvalidUsage::transactionUndoneBeforeCommit($e) : $e;
            }
        }
        $connection->commit();
        // These run even later. MySQL has no way to ask.
        if ($id !== '' && $connection->getEventDispatcher()?->hasListeners(TransactionCommitting::class) === true
            && $this->value($pdo, "SELECT pg_xact_status('$id')") !== 'committed') {
            throw InvalidUsage::transactionUndoneBeforeCommit();
        }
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
            // The server undoes the transactions of a connection that is gone. For its PDO, see isAlive().
            if (! $this->causedByLostConnection($e)) {
                throw $e;
            }
        }
    }

    public function startsFromNothing(): bool
    {
        return $this->ofTheTest($this->connection()) === 0;
    }

    /** The first releases of Laravel 13 keep a PDO that died inside a transaction, and it believes that it is still in one. */
    private function isAlive(Connection $connection): bool
    {
        try {
            $connection->getPdo()->query('SELECT 1');
        } catch (\PDOException $e) {
            if ($this->causedByLostConnection($e)) {
                $connection->disconnect();

                return false;
            }
        }

        return true;
    }

    /**
     * Without preparing it: a libpq older than 17 frees each prepared statement with a DEALLOCATE. For PostgreSQL that is
     * already a query, and after one the isolation level cannot change.
     */
    private function value(\PDO $pdo, string $sql): string
    {
        $statement = $pdo->prepare($sql, [\PDO::ATTR_EMULATE_PREPARES => true]);
        $statement->execute();
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : '';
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
