<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SoleClaim\RunResult;

final class RunResultTest extends TestCase
{
    public function testEveryClaimedUnitIsAccountedFor(): void
    {
        self::assertSame(10, new RunResult(claimed: 10, completed: 4, failed: 3, released: 2, lost: 1)->claimed);

        $this->expectException(\LogicException::class);
        new RunResult(claimed: 10, completed: 4, failed: 3, released: 2, lost: 0);
    }
}
