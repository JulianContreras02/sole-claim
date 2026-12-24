<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/** @internal */
enum Platform
{
    case MySql;
    case PostgreSql;

    /** @throws InvalidUsage */
    public static function ofDriver(string $driver): self
    {
        return match ($driver) {
            'mysql' => self::MySql,
            'pgsql' => self::PostgreSql,
            default => throw InvalidUsage::unsupportedDriver($driver),
        };
    }
}
