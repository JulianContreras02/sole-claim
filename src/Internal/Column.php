<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

/** @internal The value of a column, whatever type the driver gives it: options of the user's connection change it. */
final class Column
{
    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : throw new \UnexpectedValueException('The database returned something that is not a number.');
    }

    public static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : throw new \UnexpectedValueException('The database returned something that is not a text.');
    }
}
