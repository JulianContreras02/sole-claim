<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SoleClaim\Internal\Column;
use SoleClaim\Internal\Connection;
use SoleClaim\Internal\Platform;
use SoleClaim\InvalidUsage;
use SoleClaim\SoleClaim;
use SoleClaim\UnsafeTimings;

/** Mistakes that are caught before touching the database, and the numbers and names their messages carry. */
final class MisuseTest extends TestCase
{
    public function testAnotherEngineIsRejectedByName(): void
    {
        $this->expectExceptionObject(InvalidUsage::unsupportedDriver('sqlite'));

        SoleClaim::usingPdo(new \PDO('sqlite::memory:'));
    }

    public function testAConnectionThatHidesItsErrorsIsRejected(): void
    {
        $this->expectExceptionObject(InvalidUsage::silentPdo());

        SoleClaim::usingPdo(new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]));
    }

    public function testATableNameIsNeverSql(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('platform')->willReturn(Platform::MySql);
        new SoleClaim($connection, 'app.work_units_2');

        foreach (['', 'a b', 'a;b', 'a.b.c', '.a', 'a.', "a\n", 'a`b', 'ñ'] as $name) {
            try {
                new SoleClaim($connection, $name);
                self::fail("Accepted: $name");
            } catch (InvalidUsage $e) {
                self::assertStringContainsString("The table name \"$name\"", $e->getMessage());
            }
        }
    }

    public function testTheMessageNamesUpToFiveForgottenUnits(): void
    {
        self::assertStringContainsString('5 of 9 units (a, b, c, d, e).', InvalidUsage::unitsLeftOpen(['a', 'b', 'c', 'd', 'e'], 9)->getMessage());
        self::assertStringContainsString('6 of 9 units (a, b, c, d, e…).', InvalidUsage::unitsLeftOpen(['a', 'b', 'c', 'd', 'e', 'f'], 9)->getMessage());
    }

    public function testTheMessageSaysHowMuchTimeTheJobNeeds(): void
    {
        self::assertStringContainsString('Leave the job 71 s or more', UnsafeTimings::timeoutTooShort('w', 50, 20, 60)->getMessage());
    }

    public function testAValueOfAnUnexpectedTypeIsNotUsed(): void
    {
        foreach ([static fn(): int => Column::int('x'), static fn(): int => Column::int(null), static fn(): string => Column::text(null), static fn(): string => Column::text(1)] as $read) {
            try {
                $read();
                self::fail('It must throw.');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('The database returned something that is not a', $e->getMessage());
            }
        }
    }
}
