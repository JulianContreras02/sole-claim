<?php

declare(strict_types=1);

namespace SoleClaim\Laravel\Internal;

use Illuminate\Database\Connection as Illuminate;
use SoleClaim\Internal\Connection;
use SoleClaim\Internal\Platform;

/** @internal Resolves the connection on every call, so it survives a reconnect and joins DB::transaction(). */
final class IlluminateConnection implements Connection
{
    /**
     * @param \Closure(): Illuminate $resolve
     * @param \Closure(): ?object    $transactions db.transactions; tells the wrapper of RefreshDatabase from a transaction of the user
     */
    public function __construct(
        \Closure $resolve, // @phpstan-ignore constructor.unusedParameter (signature only)
        \Closure $transactions, // @phpstan-ignore constructor.unusedParameter (signature only)
    ) {}

    public function platform(): Platform
    {
        throw new \LogicException('Not implemented');
    }

    public function execute(string $sql, array $params = []): int
    {
        throw new \LogicException('Not implemented');
    }

    public function select(string $sql, array $params = []): array
    {
        throw new \LogicException('Not implemented');
    }

    public function close(\Closure $guard, ?\Closure $write): bool
    {
        throw new \LogicException('Not implemented');
    }

    public function ownTransaction(string $operation, \Closure $work): mixed
    {
        throw new \LogicException('Not implemented');
    }

    public function abandonOpenTransaction(): bool
    {
        throw new \LogicException('Not implemented');
    }
}
