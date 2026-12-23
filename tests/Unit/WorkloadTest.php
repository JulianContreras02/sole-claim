<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoleClaim\InvalidUsage;
use SoleClaim\UnsafeTimings;
use SoleClaim\Workload;

final class WorkloadTest extends TestCase
{
    public function testTheShortestSafeLeaseLeavesMoreThanOneSecondOfMargin(): void
    {
        self::assertSame(27, new Workload('invoices', chunkSize: 10, worstChunkSeconds: 25, leaseSeconds: 27)->leaseSeconds);
    }

    public function testALeaseThatCanExpireDuringAChunkIsRejectedAndTheMessageSaysTheNumberToUse(): void
    {
        $this->expectException(UnsafeTimings::class);
        $this->expectExceptionMessage('Raise leaseSeconds to 27 or more');

        new Workload('invoices', chunkSize: 10, worstChunkSeconds: 25, leaseSeconds: 26);
    }

    /** @return iterable<string, array{string, int, int, string}> */
    public static function unusable(): iterable
    {
        yield 'empty name' => ['', 10, 25, 'The workload name is empty'];
        yield 'name that does not fit its column' => [str_repeat('é', 65), 10, 25, 'longer than 64 characters'];
        yield 'empty chunk' => ['invoices', 0, 25, 'chunkSize must be between 1 and 1000; 0 given'];
        yield 'oversized chunk' => ['invoices', 1001, 25, 'chunkSize must be between 1 and 1000; 1001 given'];
        yield 'no time to work' => ['invoices', 10, 0, 'worstChunkSeconds must be 1 or more; 0 given'];
    }

    #[DataProvider('unusable')]
    public function testUnusableValuesAreRejected(string $name, int $chunkSize, int $worstChunkSeconds, string $message): void
    {
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage($message);

        new Workload($name, $chunkSize, $worstChunkSeconds, leaseSeconds: 60);
    }

    public function testTheLimitsThemselvesAreAccepted(): void
    {
        self::assertSame(1000, new Workload(str_repeat('é', 64), 1000, 1, 3)->chunkSize);
        self::assertSame(1, new Workload('i', 1, 1, 3)->chunkSize);
    }
}
