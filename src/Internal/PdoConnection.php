<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/** @internal */
final class PdoConnection implements Connection
{
    /** @throws InvalidUsage */
    public function __construct(\PDO $pdo)
    {
        if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw InvalidUsage::silentPdo();
        }
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if (! in_array($driver, ['mysql', 'pgsql'], true)) {
            throw InvalidUsage::unsupportedDriver(is_string($driver) ? $driver : 'unknown');
        }
    }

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

    public function transactional(\Closure $work): mixed
    {
        throw new \LogicException('Not implemented');
    }

    public function ownTransaction(\Closure $work): mixed
    {
        throw new \LogicException('Not implemented');
    }

    public function abandonOpenTransaction(): bool
    {
        throw new \LogicException('Not implemented');
    }
}
