<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/** @internal */
final class PdoConnection implements Connection
{
    private const int MAX_TRIES = 5;

    private readonly Platform $platform;

    private int $savepoints = 0;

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
            $savepoint = 'sole_claim_' . ++$this->savepoints;
            try {
                $this->openSavepoint($savepoint);
                $won = $guard();
                if ($won && $write !== null) {
                    $writing = true;
                    $write();
                }
                if ($joined || $writing) {
                    $this->proveStillOpen($savepoint);
                }
                if (! $joined) {
                    $this->pdo->commit();
                }

                return $won;
            } catch (\Throwable $e) {
                $this->undo($joined ? $savepoint : null);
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
                $this->undo(null);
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

    /** Never hides the error that led here: after a deadlock, MySQL no longer has the savepoint. */
    private function undo(?string $savepoint): void
    {
        try {
            if ($savepoint !== null) {
                $this->pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (\PDOException) {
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
