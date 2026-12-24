<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/** @internal */
final class PdoSession implements DatabaseSession
{
    private readonly Platform $platform;

    /** @throws InvalidUsage */
    public function __construct(private readonly \PDO $pdo)
    {
        if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw InvalidUsage::silentPdo();
        }
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->platform = Platform::ofDriver(is_string($driver) ? $driver : 'unknown');
    }

    public function platform(): Platform
    {
        return $this->platform;
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    public function execute(string $sql, array $params): int
    {
        return max(0, $this->statement($sql, $params)->rowCount());
    }

    public function select(string $sql, array $params): array
    {
        /** @var list<array<string, mixed>> */
        return $this->statement($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function depth(): int
    {
        return (int) $this->pdo->inTransaction();
    }

    public function begin(bool $readCommitted): void
    {
        // MySQL wants the level before the transaction it applies to; PostgreSQL, inside it.
        if ($readCommitted && $this->platform === Platform::MySql) {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $this->pdo->beginTransaction();
        if ($readCommitted && $this->platform === Platform::PostgreSql) {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollBack(int $depth): void
    {
        if ($depth === 0) {
            $this->pdo->rollBack();
        }
    }

    public function startsFromNothing(): bool
    {
        return true;
    }

    /** @param list<scalar|null> $params */
    private function statement(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $i => $value) {
            // execute($params) would send false as an empty string.
            $statement->bindValue($i + 1, $value, match (true) {
                is_bool($value) => \PDO::PARAM_BOOL,
                is_int($value) => \PDO::PARAM_INT,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }
}
