<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoleClaim\Internal\Text;

final class TextTest extends TestCase
{
    /** @return iterable<string, array{string|null, string|null}> */
    public static function values(): iterable
    {
        yield 'fits exactly, counted in characters' => ['ñandú', null];
        yield 'null' => [null, 'is null'];
        yield 'empty' => ['', 'is empty'];
        yield 'one character too many' => ['ñandús', 'is longer than 5 characters'];
        yield 'NUL byte' => ["a\0b", 'contains a NUL byte'];
        yield 'binary' => ["\xC3", 'is not valid UTF-8 (convert binary values, such as a BINARY(16) UUID, to text)'];
        yield 'the string zero' => ['0', null];
    }

    #[DataProvider('values')]
    public function testProblem(?string $value, ?string $expected): void
    {
        self::assertSame($expected, Text::problem($value, 5));
    }
}
