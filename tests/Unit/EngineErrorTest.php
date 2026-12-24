<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoleClaim\Internal\EngineError;

final class EngineErrorTest extends TestCase
{
    /** @return iterable<string, array{string|null, bool}> */
    public static function states(): iterable
    {
        yield 'MySQL deadlock and PostgreSQL serialization failure' => ['40001', true];
        yield 'PostgreSQL deadlock' => ['40P01', true];
        yield 'MySQL lock wait timeout: it already waited for long' => ['HY000', false];
        yield 'duplicate key' => ['23505', false];
        yield 'no state at all' => [null, false];
    }

    #[DataProvider('states')]
    public function testIsRetryable(?string $state, bool $expected): void
    {
        $e = new \PDOException('x');
        $e->errorInfo = $state === null ? null : [$state, 0, 'x'];

        self::assertSame($expected, EngineError::isRetryable($e));
        self::assertSame($expected, EngineError::isRetryable(new \RuntimeException('wrapped by a framework', 0, $e)));
    }

    public function testAnErrorThatIsNotFromTheDatabaseHasNoState(): void
    {
        self::assertNull(EngineError::sqlState(new \RuntimeException('x')));
    }
}
