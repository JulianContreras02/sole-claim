<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/** @internal The only door to the database: the six operations of the ADR. Not an extension point. */
interface Connection
{
    public function platform(): Platform;

    /**
     * @param list<scalar|null> $params
     *
     * @return int<0, max> affected rows
     *
     * @phpstan-impure
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * @param list<scalar|null> $params
     *
     * @return list<array<string, mixed>>
     *
     * @phpstan-impure
     */
    public function select(string $sql, array $params = []): array;

    /**
     * Runs $guard and, only if it returns true, $write, both in one transaction: joins the open one, or opens its own.
     *
     * $guard may be repeated after a serialization failure, as nothing of the user has run yet. $write never is.
     *
     * @param \Closure(): bool       $guard
     * @param \Closure(): mixed|null $write
     *
     * @return bool what $guard returned; true also means that the transaction was still alive when it ended
     *
     * @throws InvalidUsage the transaction ended before its time
     * @throws \Throwable   whatever $write throws
     *
     * @phpstan-impure
     */
    public function close(\Closure $guard, ?\Closure $write): bool;

    /**
     * For everything else: a new READ COMMITTED transaction, repeated after a deadlock.
     *
     * @template T
     *
     * @param string       $operation public method on whose behalf it runs, for the error message
     * @param \Closure(): T $work
     *
     * @return T
     *
     * @throws InvalidUsage if one is already open; the database is not touched
     *
     * @phpstan-impure
     */
    public function ownTransaction(string $operation, \Closure $work): mixed;

    /**
     * Rolls back what the user's code left open. Only legal after an own transaction, which proved nothing was open.
     *
     * @return bool whether there was something open
     *
     * @phpstan-impure
     */
    public function abandonOpenTransaction(): bool;
}
