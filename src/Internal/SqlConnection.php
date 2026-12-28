<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use Pdo\Mysql;
use SoleClaim\InvalidUsage;

/** @internal What each transaction guarantees, on top of whatever opens it. */
final class SqlConnection implements Connection
{
    private const int MAX_TRIES = 5;

    /** Of the process, not of the object: two objects may share a PDO, and MySQL replaces a savepoint of the same name. */
    private static int $savepoints = 0;

    public function __construct(private readonly DatabaseSession $session) {}

    public function platform(): Platform
    {
        return $this->session->platform();
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->session->execute($sql, $params);
    }

    public function select(string $sql, array $params = []): array
    {
        return $this->session->select($sql, $params);
    }

    public function close(\Closure $guard, ?\Closure $write): bool
    {
        $depth = $this->session->depth();
        $joined = $depth > 0;
        for ($try = 1; ; $try++) {
            // A close may run inside the writes of another one: each needs its own.
            $savepoint = 'sole_claim_' . ++self::$savepoints;
            $writing = $opened = $committing = false;
            try {
                if (! $joined) {
                    $this->session->begin(readCommitted: false);
                }
                $this->openSavepoint($savepoint);
                $opened = true;
                $won = $guard();
                if ($won && $write !== null) {
                    $writing = true;
                    $this->write($write);
                }
                if ($joined || $writing) {
                    $this->proveStillOpen($savepoint, max(1, $depth));
                }
                if (! $joined) {
                    $committing = true;
                    $this->session->commit();
                }

                return $won;
            } catch (\Throwable $e) {
                if (! $joined) {
                    $this->undo($e);
                } elseif ($opened) {
                    $this->undoTo($savepoint, $depth, $e);
                }
                if ($joined || $writing || $committing || $try === self::MAX_TRIES || ! $this->canRepeat($e)) {
                    throw $e;
                }
            }
        }
    }

    public function ownTransaction(string $operation, \Closure $work): mixed
    {
        if ($this->session->depth() > 0) {
            throw InvalidUsage::insideTransaction($operation);
        }
        for ($try = 1; ; $try++) {
            $committing = false;
            try {
                $this->session->begin(readCommitted: true);
                $result = $work();
                $committing = true; // from here on, what fails may be a listener, with everything saved
                $this->session->commit();

                return $result;
            } catch (\Throwable $e) {
                $this->undo($e);
                if ($committing || $try === self::MAX_TRIES || ! $this->canRepeat($e)) {
                    throw $e;
                }
                usleep(random_int(1_000, 5_000 * 2 ** $try));
            }
        }
    }

    public function abandonOpenTransaction(): bool
    {
        if ($this->session->depth() === 0) {
            return false;
        }
        $this->session->rollBack(0);

        return true;
    }

    private function canRepeat(\Throwable $e): bool
    {
        return EngineError::isRetryable($e) && $this->session->startsFromNothing();
    }

    /**
     * An error the user caught may have ended their transaction. PostgreSQL then refuses the savepoint. MySQL accepts it,
     * and would commit the guard on its own; but after that answer PDO knows that there is no transaction.
     *
     * @throws InvalidUsage
     */
    private function openSavepoint(string $savepoint): void
    {
        $pdo = $this->session->pdo();
        try {
            $pdo->exec("SAVEPOINT $savepoint");
        } catch (\PDOException $e) {
            throw EngineError::sqlState($e) === '25P02' ? InvalidUsage::transactionAlreadyGone($e) : $e;
        }
        if (! $pdo->inTransaction()) {
            throw InvalidUsage::transactionAlreadyGone();
        }
    }

    /**
     * An error swallowed inside the writes may have undone the transaction, and the commit of what is left would not
     * complain. The savepoint does: it is gone, or the transaction is aborted.
     *
     * @throws InvalidUsage
     */
    private function proveStillOpen(string $savepoint, int $depth): void
    {
        $pdo = $this->session->pdo();
        $now = $this->session->depth();
        if ($now > $depth) {
            throw InvalidUsage::transactionLeftOpenByWrite();
        }
        if ($now < $depth || ! $pdo->inTransaction()) {
            throw InvalidUsage::transactionEndedByWrite();
        }
        try {
            $pdo->exec("RELEASE SAVEPOINT $savepoint");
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
        $pdo = $this->session->pdo();
        $unbuffered = $this->platform() === Platform::MySql && ! (bool) $pdo->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY);
        if ($unbuffered) {
            $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
        try {
            $write();
            if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
                throw InvalidUsage::silentPdo();
            }
        } finally {
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            if ($unbuffered) {
                $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
            }
        }
    }

    /**
     * Back to the savepoint or, if that is not possible, to before the whole transaction. The second goes straight to PDO:
     * whoever opened the transaction still believes in it, so its commit fails instead of saving half of the writes.
     *
     * @throws InvalidUsage
     */
    private function undoTo(string $savepoint, int $depth, \Throwable $cause): void
    {
        try {
            $this->session->rollBack($depth); // what the writes left open inside
            $this->session->pdo()->exec("ROLLBACK TO SAVEPOINT $savepoint");
        } catch (\Throwable) {
            $this->attempt(fn(): bool => $this->session->pdo()->rollBack(), $cause);
        }
    }

    /** @throws InvalidUsage */
    private function undo(\Throwable $cause): void
    {
        $this->attempt(fn() => $this->session->rollBack(0), $cause);
    }

    /**
     * An error here does not hide the one that led here, with one exception: the transaction is still alive and nothing can
     * end it.
     *
     * @throws InvalidUsage
     */
    private function attempt(\Closure $rollBack, \Throwable $cause): void
    {
        try {
            $rollBack();
        } catch (\Throwable $e) {
            if ($e instanceof \PDOException && EngineError::isBusy($e)) {
                throw InvalidUsage::cannotUndo($cause);
            }
        }
    }
}
