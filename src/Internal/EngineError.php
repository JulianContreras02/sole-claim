<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

/** @internal Reads the SQLSTATE the engine gave; never the class of the exception nor its message. */
final class EngineError
{
    public static function sqlState(\Throwable $e): ?string
    {
        // Laravel wraps the original, and its DeadlockException carries no errorInfo of its own.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $state = $cause instanceof \PDOException ? ($cause->errorInfo[0] ?? null) : null;
            if (is_string($state)) {
                return $state;
            }
        }

        return null;
    }

    /** Whether the engine undid the transaction and a second try can work: a deadlock or a serialization failure. */
    public static function isRetryable(\Throwable $e): bool
    {
        // 40001 is also MySQL's 1213. Its lock wait timeout (1205, HY000) already waited for long: not repeated.
        return in_array(self::sqlState($e), ['40001', '40P01'], true);
    }

    /** MySQL refuses every statement, a rollback included, while a result without a buffer is being read. */
    public static function isBusy(\PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 2014;
    }
}
