<?php

declare(strict_types=1);

namespace SoleClaim;

/** The calling code needs a change. Retrying does not help. */
final class InvalidUsage extends \LogicException implements SoleClaimException
{
    /** @internal */
    public static function insideTransaction(string $operation): self
    {
        return new self("$operation() was called inside an open transaction. It commits its own work, and a rollback of yours would erase it. "
            . "Call $operation() outside the transaction; to write together with a unit, pass your writes to Unit::complete(). If you did not open it, an earlier job or request of this process left it open.");
    }

    /** @internal */
    public static function transactionLeftOpen(): self
    {
        return new self('The work returned with a transaction still open. It was rolled back, with every unit completed inside it. '
            . 'Commit before returning or, better, pass your writes to Unit::complete() and let it open and commit the transaction.');
    }

    /** @internal */
    public static function transactionEndedByWrite(?\Throwable $previous = null): self
    {
        return new self('The closure passed to Unit::complete() ended the transaction it runs in, so nothing proves that the unit and its writes were saved together. '
            . 'Remove any commit, rollback or, on MySQL, DDL statement (it commits implicitly) from the closure. If it catches a database error, it must rethrow it.', previous: $previous);
    }

    /** @internal */
    public static function transactionUndoneBeforeCommit(?\Throwable $previous = null): self
    {
        return new self('A transaction of sole-claim was undone before its commit, and nothing of it was saved. Some code of the application caught a database error inside it: '
            . 'a listener of DB::listen() or of the events of a transaction, or the closure passed to Unit::complete(). It must rethrow it, or use another connection.', previous: $previous);
    }

    /** @internal */
    public static function transactionLeftOpenByWrite(): self
    {
        return new self('The closure passed to Unit::complete() opened another transaction and did not end it. Nothing was saved. '
            . 'Commit it before the closure returns or, better, remove it: the closure already runs in one.');
    }

    /** @internal */
    public static function transactionAlreadyGone(?\Throwable $previous = null): self
    {
        return new self('The database already rolled back the transaction around Unit::complete(): an earlier error was caught inside it. '
            . 'The unit was not touched. Let that error leave the transaction, and repeat the transaction as a whole.', previous: $previous);
    }

    /** @internal */
    public static function transactionUnknownToLaravel(): self
    {
        return new self('Unit::complete() was called inside a transaction that Laravel does not know, so it cannot keep the unit and your writes together if the connection is lost. '
            . 'Open it with DB::transaction() and not with a BEGIN of your own.');
    }

    /** @internal */
    public static function cannotUndo(\Throwable $previous): self
    {
        return new self('The writes passed to Unit::complete() failed and could not be undone, because a result without a buffer was still being read. '
            . 'Do not commit this transaction: free the result and roll it back. To avoid it, do not turn off Pdo\Mysql::ATTR_USE_BUFFERED_QUERY inside the closure.', previous: $previous);
    }

    /**
     * @internal
     *
     * @param non-empty-list<string> $keys
     */
    public static function unitsLeftOpen(array $keys, int $claimed): self
    {
        $sample = implode(', ', array_slice($keys, 0, 5)) . (count($keys) > 5 ? '…' : '');

        return new self('The work returned without resolving ' . count($keys) . " of $claimed units ($sample). They were recorded as failed. "
            . 'Call complete(), completeWithoutWriting() or fail() on every unit. If you did, the transaction around those calls was rolled back.');
    }

    /** @internal */
    public static function completedTwice(string $key): self
    {
        return new self("Unit \"$key\" was already completed by this run, and its outcome cannot change. Remove the second call.");
    }

    /** @internal */
    public static function completedAfterFail(string $key): self
    {
        return new self("Unit \"$key\" was marked with fail() and cannot be completed in the same chunk. Call one or the other; \"continue\" is probably missing after fail().");
    }

    /** @internal */
    public static function usedAfterItsChunk(string $key): self
    {
        return new self("Unit \"$key\" was used after its chunk ended. Resolve every unit before the work returns; do not keep them for later.");
    }

    /** @internal */
    public static function badText(string $what, string $problem): self
    {
        return new self("$what $problem.");
    }

    /** @internal */
    public static function outOfRange(string $what, int $given, int $min, ?int $max): self
    {
        return new self("$what must be " . ($max === null ? "$min or more" : "between $min and $max") . "; $given given.");
    }

    /** @internal */
    public static function emptySource(): self
    {
        return new self('The source query is empty.');
    }

    /** @internal */
    public static function namedPlaceholders(): self
    {
        return new self('The source query takes positional parameters only: use "?" in the SQL and pass a list of values.');
    }

    /** @internal */
    public static function listInsteadOfPairs(): self
    {
        return new self('Source::iterable() takes pairs of unit key => partition key, and this is a plain list: its units would be 0, 1, 2… '
            . 'Use the unit as the key, for example: [\'a.csv\' => \'supplier-1\'].');
    }

    /** @internal */
    public static function keysMixedUp(string $key): self
    {
        return new self("The unit \"$key\" looks new but cannot be inserted: the unique key of the control table takes it for another unit. "
            . 'Create the table from the DDL in resources/schema, without changing the collation of its columns.');
    }

    /** @internal */
    public static function sourceColumns(\Throwable $previous): self
    {
        return new self('The source query must return the columns unit_key, partition_key and sort_key. '
            . 'Add the missing alias, for example: SELECT id AS unit_key, account_id AS partition_key, created_at AS sort_key FROM …', previous: $previous);
    }

    /** @internal */
    public static function unsupportedDriver(string $driver): self
    {
        return new self("The \"$driver\" driver is not supported. Use a MySQL or PostgreSQL connection.");
    }

    /** @internal */
    public static function silentPdo(): self
    {
        return new self('PDO must throw its errors: set PDO::ATTR_ERRMODE to PDO::ERRMODE_EXCEPTION.');
    }

    /** @internal */
    public static function notUtf8(string $used): self
    {
        return new self("The connection must use UTF-8, and it uses \"$used\": different keys could be registered as the same unit. "
            . 'On MySQL add charset=utf8mb4 to the DSN; on PostgreSQL, set client_encoding to UTF8.');
    }
}
