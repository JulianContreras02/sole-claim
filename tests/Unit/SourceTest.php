<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SoleClaim\InvalidUsage;
use SoleClaim\Source;

final class SourceTest extends TestCase
{
    public function testTheQueryLosesTheSemicolonThatWouldBreakTheSubquery(): void
    {
        self::assertSame('SELECT 1', Source::query("SELECT 1;\n")->sql);
    }

    public function testAnEmptyQueryIsRejected(): void
    {
        $this->expectException(InvalidUsage::class);

        Source::query(' ; ');
    }

    public function testNamedPlaceholdersAreRejected(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('use "?" in the SQL');

        Source::query('SELECT :since', ['since' => '2026-12-01']); // @phpstan-ignore argument.type (the mistake under test)
    }

    public function testAPlainListIsRejectedBecauseItsIndexesWouldBecomeTheUnits(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage("['a.csv' => 'supplier-1']");

        Source::iterable(['a.csv', 'b.csv']);
    }

    public function testPairsAndNothingAtAllAreAccepted(): void
    {
        self::assertSame(['a.csv' => 'supplier-1'], Source::iterable(['a.csv' => 'supplier-1'])->pairs);
        self::assertSame([], Source::iterable([])->pairs);
    }
}
