<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/**
 * @internal How to send a statement and how to open and end a transaction: with a PDO, or through the framework that manages
 * it. When to do so, and what each transaction guarantees, is decided once, in {@see SqlConnection}.
 */
interface DatabaseSession
{
    /** Does not connect. */
    public function platform(): Platform;

    /**
     * The live one: after a reconnection it may be another.
     *
     * @throws InvalidUsage it does not throw its errors
     */
    public function pdo(): \PDO;

    /**
     * Only inside a transaction.
     *
     * @param list<scalar|null> $params
     *
     * @return int<0, max> affected rows
     *
     * @phpstan-impure
     */
    public function execute(string $sql, array $params): int;

    /**
     * @param list<scalar|null> $params
     *
     * @return list<array<string, mixed>>
     *
     * @phpstan-impure
     */
    public function select(string $sql, array $params): array;

    /**
     * How many transactions are open, one inside another. The one that a test wraps itself in does not count.
     *
     * @return int<0, max>
     *
     * @phpstan-impure
     */
    public function depth(): int;

    /** @phpstan-impure */
    public function begin(bool $readCommitted): void;

    /**
     * @throws InvalidUsage it was undone before, and the engine would not say so
     *
     * @phpstan-impure
     */
    public function commit(): void;

    /**
     * Undoes and ends the transactions beyond that depth.
     *
     * @phpstan-impure
     */
    public function rollBack(int $depth): void;

    /** Whether begin() starts from nothing: only then can the work be repeated after a deadlock. */
    public function startsFromNothing(): bool;
}
