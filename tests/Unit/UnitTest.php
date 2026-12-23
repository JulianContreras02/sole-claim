<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SoleClaim\Internal\UnitStore;
use SoleClaim\InvalidUsage;
use SoleClaim\Unit;

final class UnitTest extends TestCase
{
    public function testTheIdempotencyKeyDependsOnlyOnTheWorkloadAndTheUnit(): void
    {
        $store = self::createStub(UnitStore::class);
        $first = new Unit('invoices', '42', 1, 7, 'token-a', $store);
        $retried = new Unit('invoices', '42', 5, 7, 'token-b', $store);

        // The literal is the compatibility promise: a receiver that already saw it must keep recognising it.
        self::assertSame('be6a6e77690b6a5ff6c7cb2fc2586f3d607ead86e6e0b19990fba0075a3e5ea9', $first->idempotencyKey);
        self::assertSame($first->idempotencyKey, $retried->idempotencyKey);
        self::assertNotSame($first->idempotencyKey, new Unit('invoice', 's42', 1, 7, 'token-a', $store)->idempotencyKey);
    }

    public function testItClosesItsOwnRowWithItsOwnTokenAndReportsALoss(): void
    {
        $write = static fn(): null => null;
        $store = $this->createMock(UnitStore::class);
        $store->expects($this->once())->method('complete')->with(7, 'token-a', 'issued', $write)->willReturn(false);

        self::assertFalse(new Unit('invoices', '42', 1, 7, 'token-a', $store)->complete('issued', $write));
    }

    public function testCompletingAfterAFailureNamesTheMissingContinue(): void
    {
        $unit = new Unit('invoices', '42', 1, 7, 'token-a', self::createStub(UnitStore::class));
        $unit->fail('The service answered 422');

        self::assertSame('The service answered 422', $unit->failure());
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('"continue" is probably missing after fail()');

        (void) $unit->completeWithoutWriting('issued');
    }

    public function testAnOutcomeThatDoesNotFitItsColumnIsRejected(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('The outcome is longer than 64 characters');

        (void) new Unit('invoices', '42', 1, 7, 'token-a', self::createStub(UnitStore::class))->completeWithoutWriting(str_repeat('x', 65));
    }
}
