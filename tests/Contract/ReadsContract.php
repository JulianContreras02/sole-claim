<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Contract;

use SoleClaim\ClaimablePartition;
use SoleClaim\PartitionStatus;
use SoleClaim\Source;
use SoleClaim\Tests\Support\StoreTestCase;
use SoleClaim\Workload;

abstract class ReadsContract extends StoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (void) $this->soleClaim->register($this->work, Source::iterable([
            'done 1' => '7', 'done 2' => '7', 'in flight' => '7', 'abandoned' => '7', 'abandoned before' => '7', 'failed' => '7', 'failed too' => '7', 'waiting' => '7',
            'failed and in flight' => '7', 'failed and abandoned' => '7',
            'other' => 'q', 'closed' => 'all closed',
        ]));
        (void) $this->soleClaim->register(new Workload('x', 1, 1, 3), Source::iterable(['another workload' => '7']));
        $at = static fn(int $seconds): string => static::onMySql() ? "UTC_TIMESTAMP(6) + INTERVAL $seconds SECOND" : "now() + interval '$seconds seconds'";
        foreach ([
            "state = 'completed', completed_at = {$at(-5)}" => ['done 1', 'done 2', 'closed'],
            "leased_until = {$at(50)}, times_claimed = 1" => ['in flight', 'failed and in flight'],
            "leased_until = {$at(-50)}, times_claimed = 1" => ['abandoned', 'failed and abandoned'],
            "leased_until = {$at(-100)}" => ['abandoned before'],
        ] as $set => $keys) {
            $this->db->exec("UPDATE {$this->table} SET $set WHERE unit_key IN ('" . implode("', '", $keys) . "')");
        }
        $this->db->exec("UPDATE {$this->table} SET first_failed_at = {$at(-500)} WHERE unit_key LIKE 'failed%' OR unit_key = 'done 1'");
    }

    public function testClaimableCountsWhatARunWouldFindNow(): void
    {
        $claimable = $this->soleClaim->claimable($this->work);
        usort($claimable, static fn(ClaimablePartition $a, ClaimablePartition $b): int => strcmp($a->partition, $b->partition));

        self::assertEquals([new ClaimablePartition('7', 6), new ClaimablePartition('q', 1)], $claimable);
        self::assertSame('7', $claimable[0]->partition, 'a string, as run() expects it');
    }

    public function testStatusCountsEveryUnitOnce(): void
    {
        $status = $this->soleClaim->status($this->work);
        usort($status, static fn(PartitionStatus $a, PartitionStatus $b): int => strcmp($a->partition, $b->partition));

        self::assertCount(3, $status);
        [$seven, $closed, $other] = $status;
        self::assertSame(['7', 2, 2, 3, 2, 1], [$seven->partition, $seven->completed, $seven->inFlight, $seven->abandoned, $seven->failed, $seven->waiting]);
        self::assertEqualsWithDelta(100, $seven->abandonedForSeconds, 2, 'since the oldest one');
        self::assertEquals(new PartitionStatus('all closed', 1, 0, 0, 0, 0, null), $closed);
        self::assertEquals(new PartitionStatus('q', 0, 0, 0, 0, 1, null), $other);
    }

    public function testBothMayBeReadInsideATransaction(): void
    {
        $this->db->beginTransaction();

        self::assertCount(2, $this->soleClaim->claimable($this->work));
        self::assertCount(3, $this->soleClaim->status($this->work));
        self::assertTrue($this->db->inTransaction());
    }
}
