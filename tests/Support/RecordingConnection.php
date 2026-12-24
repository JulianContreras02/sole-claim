<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

use SoleClaim\Internal\Connection;
use SoleClaim\Internal\Platform;

/** Passes everything on, keeps the reads that went through, and lets a test act right after one of them. */
final class RecordingConnection implements Connection
{
    /** @var list<array{string, list<scalar|null>, int}> statement, parameters and number of rows */
    public array $selects = [];

    /** @param (\Closure(string): void)|null $afterSelect */
    public function __construct(private readonly Connection $inner, private readonly ?\Closure $afterSelect = null) {}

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
        $rows = $this->inner->select($sql, $params);
        $this->selects[] = [$sql, $params, count($rows)];
        if ($this->afterSelect !== null) {
            ($this->afterSelect)($sql);
        }

        return $rows;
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
