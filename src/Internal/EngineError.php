<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

/** @internal Reads what the engine gave; never the class of the exception nor its message. */
final class EngineError
{
    public static function sqlState(\Throwable $e): ?string
    {
        return self::told($e, 0);
    }

    /** What the engine said. Laravel adds the whole statement to the message of its exception, names of columns included. */
    public static function message(\Throwable $e): string
    {
        return self::told($e, 2) ?? '';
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

    private static function told(\Throwable $e, int $item): ?string
    {
        // Laravel wraps the original, and its DeadlockException carries no errorInfo of its own.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $told = $cause instanceof \PDOException ? ($cause->errorInfo[$item] ?? null) : null;
            if (is_string($told)) {
                return $told;
            }
        }

        return null;
    }
}
