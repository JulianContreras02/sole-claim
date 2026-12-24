<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use Pdo\Mysql;
use SoleClaim\InvalidUsage;

/** @internal */
final class PdoConnection implements Connection
{
    private const int MAX_TRIES = 5;

    private readonly Platform $platform;

    /** Of the process, not of the object: two objects may share a PDO, and MySQL replaces a savepoint of the same name. */
    private static int $savepoints = 0;

    /** @throws InvalidUsage */
    public function __construct(private readonly \PDO $pdo)
    {
        if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw InvalidUsage::silentPdo();
        }
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->platform = match ($driver) {
            'mysql' => Platform::MySql,
            'pgsql' => Platform::PostgreSql,
            default => throw InvalidUsage::unsupportedDriver(is_string($driver) ? $driver : 'unknown'),
        };
    }

    public function platform(): Platform
    {
        return $this->platform;
    }

    public function execute(string $sql, array $params = []): int
    {
        return max(0, $this->statement($sql, $params)->rowCount());
    }

    public function select(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->statement($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function close(\Closure $guard, ?\Closure $write): bool
    {
        $joined = $this->pdo->inTransaction();
        for ($try = 1; ; $try++) {
            $writing = false;
            if (! $joined) {
                $this->pdo->beginTransaction();
            }
            // A close may run inside the writes of another one: each needs its own.
            $savepoint = 'sole_claim_' . ++self::$savepoints;
            $opened = false;
            try {
                $this->openSavepoint($savepoint);
                $opened = true;
                $won = $guard();
                if ($won && $write !== null) {
                    $writing = true;
                    $this->write($write);
                }
                if ($joined || $writing) {
                    $this->proveStillOpen($savepoint);
                }
                if (! $joined) {
                    $this->pdo->commit();
                }

                return $won;
            } catch (\Throwable $e) {
                if (! $joined) {
                    $this->undo(null, $e);
                } elseif ($opened) {
                    $this->undo($savepoint, $e);
                }
                if ($joined || $writing || $try === self::MAX_TRIES || ! EngineError::isRetryable($e)) {
                    throw $e;
                }
            }
        }
    }

    public function ownTransaction(string $operation, \Closure $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw InvalidUsage::insideTransaction($operation);
        }
        for ($try = 1; ; $try++) {
            try {
                // MySQL wants the level before the transaction it applies to; PostgreSQL, inside it.
                if ($this->platform === Platform::MySql) {
                    $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                    $this->pdo->beginTransaction();
                } else {
                    $this->pdo->beginTransaction();
                    $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                }
                $result = $work();
                $this->pdo->commit();

                return $result;
            } catch (\Throwable $e) {
                $this->undo(null, $e);
                if ($try === self::MAX_TRIES || ! EngineError::isRetryable($e)) {
                    throw $e;
                }
                usleep(random_int(1_000, 5_000 * 2 ** $try));
            }
        }
    }

    public function abandonOpenTransaction(): bool
    {
        return $this->pdo->inTransaction() && $this->pdo->rollBack();
    }

    /**
     * An error the user caught may have ended their transaction. PostgreSQL then refuses the savepoint. MySQL accepts it,
     * and would commit the guard on its own; but after that answer PDO knows that there is no transaction.
     *
     * @throws InvalidUsage
     */
    private function openSavepoint(string $savepoint): void
    {
        try {
            $this->pdo->exec("SAVEPOINT $savepoint");
        } catch (\PDOException $e) {
            throw EngineError::sqlState($e) === '25P02' ? InvalidUsage::transactionAlreadyGone($e) : $e;
        }
        if (! $this->pdo->inTransaction()) {
            throw InvalidUsage::transactionAlreadyGone();
        }
    }

    /**
     * An error swallowed inside the writes may have undone the transaction, and the commit of what is left would not
     * complain. The savepoint does: it is gone, or the transaction is aborted.
     *
     * @throws InvalidUsage
     */
    private function proveStillOpen(string $savepoint): void
    {
        if (! $this->pdo->inTransaction()) {
            throw InvalidUsage::transactionEndedByWrite();
        }
        try {
            $this->pdo->exec("RELEASE SAVEPOINT $savepoint");
        } catch (\PDOException $e) {
            // 25P02: aborted. 3B001 and MySQL's 1305 (42000): no such savepoint. Anything else, such as a lost
            // connection, is not the user's doing.
            throw in_array(EngineError::sqlState($e), ['25P02', '3B001', '42000'], true) ? InvalidUsage::transactionEndedByWrite($e) : $e;
        }
    }

    /**
     * Runs the writes of the user with the two options of PDO this class depends on: errors that throw and, on MySQL, a
     * buffer. Without it, a result that was not read to the end makes the server refuse the rollback.
     *
     * @throws \Throwable
     */
    private function write(\Closure $write): void
    {
        $unbuffered = $this->platform === Platform::MySql && ! (bool) $this->pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY);
        if ($unbuffered) {
            $this->pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
        try {
            $write();
            if ($this->pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
                throw InvalidUsage::silentPdo();
            }
        } finally {
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            if ($unbuffered) {
                $this->pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
            }
        }
    }

    /**
     * Back to the savepoint or, if that is not possible, to before the whole transaction: then a commit of the user fails,
     * instead of saving half of the writes. An error here does not hide the one that led here, with one exception: the
     * transaction is still alive and nothing can end it.
     *
     * @throws InvalidUsage
     */
    private function undo(?string $savepoint, \Throwable $cause): void
    {
        if ($savepoint !== null) {
            try {
                $this->pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");

                return;
            } catch (\PDOException) {
            }
        }
        try {
            $this->pdo->rollBack();
        } catch (\PDOException $e) {
            if (EngineError::isBusy($e)) {
                throw InvalidUsage::cannotUndo($cause);
            }
        }
    }

    /** @param list<scalar|null> $params */
    private function statement(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $i => $value) {
            // execute($params) would send false as an empty string.
            $statement->bindValue($i + 1, $value, match (true) {
                is_bool($value) => \PDO::PARAM_BOOL,
                is_int($value) => \PDO::PARAM_INT,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }
}
