<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

/** @internal The PHP side of the validity rule; the SQL side lives in the registration statement and a test compares both. */
final class Text
{
    /** @return string|null what is wrong, to follow the name of the value; null if valid */
    public static function problem(?string $value, int $max): ?string
    {
        return match (true) {
            $value === null => 'is null',
            $value === '' => 'is empty',
            ! mb_check_encoding($value, 'UTF-8') => 'is not valid UTF-8 (convert binary values, such as a BINARY(16) UUID, to text)',
            str_contains($value, "\0") => 'contains a NUL byte',
            mb_strlen($value, 'UTF-8') > $max => "is longer than $max characters",
            default => null,
        };
    }
}
