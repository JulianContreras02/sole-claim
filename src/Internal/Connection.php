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
     * For the close: joins the open transaction, or opens one. Never retries.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     *
     * @phpstan-impure
     */
    public function transactional(\Closure $work): mixed;

    /**
     * For everything else: a new READ COMMITTED transaction.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     *
     * @throws InvalidUsage if one is already open; the database is not touched
     *
     * @phpstan-impure
     */
    public function ownTransaction(\Closure $work): mixed;

    /**
     * Rolls back what the user's code left open. Only legal after an own transaction, which proved nothing was open.
     *
     * @return bool whether there was something open
     *
     * @phpstan-impure
     */
    public function abandonOpenTransaction(): bool;
}
