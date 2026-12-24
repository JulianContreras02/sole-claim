<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

use SoleClaim\Internal\Connection;
use SoleClaim\Internal\Platform;

/** Passes everything on, and keeps the reads that went through. */
final class RecordingConnection implements Connection
{
    /** @var list<array{string, list<scalar|null>}> */
    public array $selects = [];

    public function __construct(private readonly Connection $inner) {}

    public function platform(): Platform
    {
        return $this->inner->platform();
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
    }

    public function select(string $sql, array $params = []): array
    {
        $this->selects[] = [$sql, $params];

        return $this->inner->select($sql, $params);
    }

    public function close(\Closure $guard, ?\Closure $write): bool
    {
        return $this->inner->close($guard, $write);
    }

    public function ownTransaction(string $operation, \Closure $work): mixed
    {
        return $this->inner->ownTransaction($operation, $work);
    }

    public function abandonOpenTransaction(): bool
    {
        return $this->inner->abandonOpenTransaction();
    }
}
