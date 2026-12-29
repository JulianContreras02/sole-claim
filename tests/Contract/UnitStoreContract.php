<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Contract;

use SoleClaim\Internal\ClaimedUnit;
use SoleClaim\Internal\Dialect;
use SoleClaim\Internal\EngineError;
use SoleClaim\Internal\Settlement;
use SoleClaim\Internal\SqlUnitStore;
use SoleClaim\InvalidUsage;
use SoleClaim\Source;
use SoleClaim\Tests\Support\Background;
use SoleClaim\Tests\Support\RecordingConnection;
use SoleClaim\Tests\Support\StoreTestCase;
use SoleClaim\Workload;

abstract class UnitStoreContract extends StoreTestCase
{
    private SqlUnitStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = $this->storeOn($this->db);
    }

    // ---- claim

    public function testAClaimedUnitBelongsToTheRunUntilItsLeaseEnds(): void
    {
        $this->register('a');
        $this->age('a');

        $claimed = $this->claim('run-1', 10);

        self::assertCount(1, $claimed);
        self::assertSame(['a', 1, false], [$claimed[0]->key, $claimed[0]->timesClaimed, $claimed[0]->reclaimed]);
        $row = $this->row('a');
        self::assertSame(['pending', 'run-1', 1], [$row['state'], $row['run_token'], self::int($row['times_claimed'])]);
        self::assertEqualsWithDelta(60, $this->secondsFromNow('leased_until', 'a'), 2);
        self::assertEqualsWithDelta(0, $this->secondsFromNow('last_transition_at', 'a'), 2);
        self::assertSame([], $this->claim('run-2', 10), 'nobody else gets it');
    }

    public function testAnExpiredLeaseIsClaimedAgainAndSaidSo(): void
    {
        $this->register('a', 'b');
        $this->claim('run-1', 1);
        $this->expire('a');

        $claimed = $this->claim('run-2', 10);

        self::assertSame([['b', 1, false], ['a', 2, true]], array_map(static fn(ClaimedUnit $u): array => [$u->key, $u->timesClaimed, $u->reclaimed], $claimed));
    }

    public function testOnlyOpenUnitsOfThatWorkloadAndPartitionAreClaimed(): void
    {
        $this->register('mine', 'closed');
        (void) $this->soleClaim->register($this->work, Source::iterable(['other partition' => 'q']));
        (void) $this->soleClaim->register(new Workload('x', 10, 10, 60), Source::iterable(['other workload' => 'p']));
        $this->db->exec("UPDATE {$this->table} SET state = 'completed' WHERE unit_key = 'closed'");

        self::assertSame(['mine'], self::keys($this->claim('run-1', 10)));
    }

    public function testTheLeastTriedGoFirstAndThenTheOldest(): void
    {
        $this->register('tried', 'z', 'a');
        $this->db->exec("UPDATE {$this->table} SET times_claimed = 1 WHERE unit_key = 'tried'");

        self::assertSame(['z', 'a'], self::keys($this->claim('run-1', 2)));
        self::assertSame(['tried'], self::keys($this->claim('run-1', 2)));
    }

    public function testAUnitLockedByAnotherSessionIsSkippedInsteadOfWaitedFor(): void
    {
        $this->register('a', 'b');
        $rival = static::engine()->connect();
        $rival->beginTransaction();
        $this->rows("SELECT id FROM {$this->table} WHERE id = ? FOR UPDATE", [$this->id('a')], $rival);
        $this->db->exec(static::onMySql() ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '1s'");

        self::assertSame(['b'], self::keys($this->claim('run-1', 10)));
    }

    public function testItLocksNoMoreUnitsThanItMayTake(): void
    {
        $this->register('a', 'b', 'c');
        $connection = new RecordingConnection($this->connectionOn($this->db));

        new SqlUnitStore($connection, new Dialect($connection->platform(), $this->table))->claim('w', 'p', 'run-1', 60, 2, 1, []);

        self::assertSame([2], array_column($connection->selects, 2));
    }

    public function testExcludedUnitsAreNotClaimed(): void
    {
        $this->register('a', 'b', 'c');
        $ids = [$this->id('a'), $this->id('c')];

        self::assertSame(['b'], self::keys($this->claim('run-1', 10, excluded: $ids)));
    }

    public function testUnitsClaimedManyTimesTravelInSmallerChunks(): void
    {
        $keys = array_map(static fn(int $i): string => "u$i", range(1, 8));
        foreach ([[0, 1, 8], [1, 1, 4], [2, 1, 2], [3, 1, 1], [40, 1, 1], [3, 5, 5], [0, 5, 8]] as [$times, $floor, $expected]) {
            $this->db->exec("DELETE FROM {$this->table}");
            $this->register(...$keys);
            $this->db->exec("UPDATE {$this->table} SET times_claimed = $times");

            self::assertCount($expected, $this->claim('run-1', 8, $floor), "claimed $times times, floor $floor");
        }
    }

    public function testAFreshUnitDoesNotShareItsChunkWithOnesThatMayKillTheWorker(): void
    {
        $this->register('new 1', 'new 2', 'new 3', 'old 1', 'old 2');
        $this->db->exec("UPDATE {$this->table} SET times_claimed = 2 WHERE unit_key LIKE 'old%'");

        self::assertSame(['new 1', 'new 2', 'new 3'], self::keys($this->claim('run-1', 8)));
    }

    public function testTheCounterOfClaimsNeverOverflows(): void
    {
        $this->register('a');
        $this->db->exec("UPDATE {$this->table} SET times_claimed = 2147483647");

        self::assertSame(2147483647, $this->claim('run-1', 1)[0]->timesClaimed);
        self::assertSame(2147483647, self::int($this->row('a')['times_claimed']));
    }

    public function testClaimRefusesToRunInsideATransaction(): void
    {
        $this->begin();

        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('run() was called inside an open transaction');
        $this->claim('run-1', 10);
    }

    // ---- complete

    public function testAClosedUnitKeepsItsOutcomeAndItsLastToken(): void
    {
        [$a] = $this->claimed('a', 'b');
        $this->db->exec("UPDATE {$this->table} SET last_error = 'an old one'");
        $this->age('a');

        self::assertTrue($this->store->complete($a->id, 'run-1', 'issued', fn() => $this->effect(1)));

        $row = $this->row('a');
        self::assertSame(['completed', 'issued', 'run-1', null, null], [$row['state'], $row['outcome'], $row['run_token'], $row['leased_until'], $row['last_error']]);
        self::assertEqualsWithDelta(0, $this->secondsFromNow('completed_at', 'a'), 2);
        self::assertEqualsWithDelta(0, $this->secondsFromNow('last_transition_at', 'a'), 2);
        self::assertSame([1], $this->effects());
        self::assertSame(['pending', 'an old one'], [$this->row('b')['state'], $this->row('b')['last_error']], 'and only that one');
    }

    public function testARunThatLostTheUnitWritesNothing(): void
    {
        [$a] = $this->claimed('a');
        $this->expire('a');
        $this->claim('run-2', 10);

        self::assertFalse($this->store->complete($a->id, 'run-1', 'issued', fn() => $this->effect(1)));
        self::assertSame([], $this->effects());
        self::assertSame(['pending', 'run-2', null], [$this->row('a')['state'], $this->row('a')['run_token'], $this->row('a')['outcome']]);

        self::assertTrue($this->store->complete($a->id, 'run-2', 'issued by the second', null));
        self::assertFalse($this->store->complete($a->id, 'run-1', 'issued', fn() => $this->effect(1)), 'nor after the other one closed it');
        self::assertSame('issued by the second', $this->row('a')['outcome']);
    }

    public function testAnExpiredLeaseThatNobodyTookIsStillValid(): void
    {
        [$a] = $this->claimed('a');
        $this->expire('a');

        self::assertTrue($this->store->complete($a->id, 'run-1', 'issued', null));
    }

    public function testClosingTwiceIsAMistakeOfTheCallerAndKeepsTheFirstOutcome(): void
    {
        [$a] = $this->claimed('a');
        self::assertTrue($this->store->complete($a->id, 'run-1', 'first', null));

        try {
            $this->store->complete($a->id, 'run-1', 'second', fn() => $this->effect(1));
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('Unit "a" was already completed by this run', $e->getMessage());
        }
        self::assertSame(['first', []], [$this->row('a')['outcome'], $this->effects()]);
    }

    public function testLosingAUnitIsNotTakenForClosingAnotherOneTwice(): void
    {
        [$a, $b] = $this->claimed('a', 'b');
        $this->store->complete($a->id, 'run-1', 'issued', null);
        $this->db->exec("UPDATE {$this->table} SET run_token = 'run-2' WHERE unit_key = 'b'");

        self::assertFalse($this->store->complete($b->id, 'run-1', 'issued', null));
    }

    /** The takeover is not committed yet when the first run tries to close: it must wait and then lose. */
    /** The transaction of the user may be looking at a picture taken before the unit was lost. */
    public function testLosingAUnitIsNoticedFromAnOldSnapshot(): void
    {
        [$a] = $this->claimed('a');
        $this->db->exec(static::onMySql() ? 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' : 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->begin();
        $this->row('a');
        static::engine()->connect()->exec("UPDATE {$this->table} SET run_token = 'run-2' WHERE id = {$a->id}");
        try {
            self::assertFalse($this->store->complete($a->id, 'run-1', 'late', null));
            self::assertTrue(static::onMySql());
        } catch (\PDOException $e) {
            self::assertFalse(static::onMySql(), $e->getMessage());
            self::assertTrue(EngineError::isRetryable($e), 'PostgreSQL asks to repeat the whole transaction');
        }
        $this->rollBack();
    }

    public function testACloseThatCrossesATakeoverLoses(): void
    {
        foreach ([null, 'REPEATABLE READ', 'SERIALIZABLE'] as $level) {
            $this->db->exec("DELETE FROM {$this->table}");
            if ($level !== null) {
                $this->db->exec(static::onMySql() ? "SET SESSION TRANSACTION ISOLATION LEVEL $level" : "SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL $level");
            }
            [$a] = $this->claimed('a');
            $rival = Background::run(function (\Closure $ready): void {
                $db = static::engine()->connect();
                $db->beginTransaction();
                $db->exec("UPDATE {$this->table} SET run_token = 'run-2' WHERE unit_key = 'a'");
                $ready();
                usleep(200_000);
                $db->commit();
            });

            self::assertFalse($this->store->complete($a->id, 'run-1', 'issued', fn() => $this->effect(1)), $level ?? 'default');
            $rival->wait();
            self::assertSame([], $this->effects());
        }
    }

    /** The other way round: the close goes first, and the takeover must not reopen the unit. */
    public function testAClaimThatCrossesACloseDoesNotTakeTheUnit(): void
    {
        [$a] = $this->claimed('a');
        $this->expire('a');

        self::assertTrue($this->store->complete($a->id, 'run-1', 'issued', function (): void {
            self::assertSame([], $this->storeOn(static::engine()->connect())->claim('w', 'p', 'run-2', 60, 10, 1, []));
        }));
        self::assertSame([], $this->claim('run-2', 10));
    }

    // ---- settle

    public function testEveryUnitOfTheChunkEndsInExactlyOnePlace(): void
    {
        [$done, $failed, $released, $lost] = $all = $this->claimed('done', 'failed', 'released', 'lost');
        $this->store->complete($done->id, 'run-1', 'issued', null);
        $this->db->exec("UPDATE {$this->table} SET run_token = 'run-2' WHERE unit_key = 'lost'");
        $this->db->exec("UPDATE {$this->table} SET last_error = 'an old one' WHERE unit_key IN ('released', 'lost')");
        $this->age('failed');
        $this->age('released');
        $before = [$this->row('done'), $this->row('lost')];

        // A reason for every one of them: only an open unit of this run can fail.
        $settlement = $this->store->settle(self::ids($all), 'run-1', [$done->id => 'late', $failed->id => 'boom', $lost->id => 'not mine']);

        self::assertEquals(new Settlement([$done->id], [$failed->id], [$released->id], [$lost->id], [['boom', [$failed->id]]]), $settlement);
        self::assertSame($before, [$this->row('done'), $this->row('lost')]);

        $row = $this->row('failed');
        self::assertSame(['pending', null, null, 'boom'], [$row['state'], $row['run_token'], $row['leased_until'], $row['last_error']]);
        self::assertEqualsWithDelta(0, $this->secondsFromNow('first_failed_at', 'failed'), 2);
        self::assertEqualsWithDelta(0, $this->secondsFromNow('last_transition_at', 'failed'), 2);

        $row = $this->row('released');
        self::assertSame(['pending', null, null, 'an old one', null], [$row['state'], $row['run_token'], $row['leased_until'], $row['last_error'], $row['first_failed_at']]);
        self::assertEqualsWithDelta(0, $this->secondsFromNow('last_transition_at', 'released'), 2);

        self::assertSame(['failed', 'released'], self::keys($this->claim('run-3', 10)), 'both can be claimed at once');
    }

    public function testTheResultFollowsTheOrderOfTheUnits(): void
    {
        $all = $this->claimed('a', 'b', 'c');
        if (! static::onMySql()) {
            $stored = fn(): array => array_column($this->rows("SELECT id FROM {$this->table} ORDER BY ctid"), 'id');
            for ($i = 0; $stored()[0] === $all[0]->id; $i++) { // each time it goes to any free place, which may be the first one
                self::assertLessThan(50, $i, 'The rows are still in order.');
                $this->age('a');
            }
            $this->db->exec('SET enable_indexscan = off');
            $this->db->exec('SET enable_bitmapscan = off');
        }

        self::assertSame(self::ids($all), $this->store->settle(self::ids($all), 'run-1', [])->released);
    }

    /** They repeat the condition by themselves: a mistake in what was read before must not touch a closed unit. */
    public function testTheWritesOfASettlementNeverReachAClosedUnit(): void
    {
        $all = $this->claimed('a', 'b');
        $connection = new RecordingConnection($this->connectionOn($this->db), function (string $sql): void {
            if (str_contains($sql, 'FOR UPDATE')) {
                $this->db->exec("UPDATE {$this->table} SET state = 'completed', outcome = 'issued'");
            }
        });

        new SqlUnitStore($connection, new Dialect($connection->platform(), $this->table))->settle(self::ids($all), 'run-1', [$all[0]->id => 'boom']);

        self::assertSame(['run-1', 'run-1', null], [$this->row('a')['run_token'], $this->row('b')['run_token'], $this->row('a')['last_error']]);
    }

    public function testOnlyTheFirstFailureIsNewsAndItsDateIsKept(): void
    {
        [$a] = $this->claimed('a');
        self::assertSame([['first', [$a->id]]], $this->store->settle([$a->id], 'run-1', [$a->id => 'first'])->startedFailing);
        $this->age('a', 'first_failed_at');
        $this->claim('run-2', 1);

        $settlement = $this->store->settle([$a->id], 'run-2', [$a->id => 'second']);

        self::assertSame([[$a->id], []], [$settlement->failed, $settlement->startedFailing]);
        self::assertSame('second', $this->row('a')['last_error']);
        self::assertEqualsWithDelta(-1000, $this->secondsFromNow('first_failed_at', 'a'), 5);
    }

    public function testFailuresAreGroupedByTheirReason(): void
    {
        [$a, $b, $c] = $all = $this->claimed('a', 'b', 'c');

        $settlement = $this->store->settle(self::ids($all), 'run-1', [$a->id => '422', $b->id => 'down', $c->id => '422']);

        self::assertSame([['422', [$a->id, $c->id]], ['down', [$b->id]]], $settlement->startedFailing);
        self::assertSame(['422', 'down', '422'], [$this->row('a')['last_error'], $this->row('b')['last_error'], $this->row('c')['last_error']]);
    }

    public function testNoReasonPreventsTheFailureFromBeingRecorded(): void
    {
        [$a, $b, $c] = $all = $this->claimed('a', 'b', 'c');

        $this->store->settle(self::ids($all), 'run-1', [$a->id => "cut \xC3", $b->id => "nul\0byte", $c->id => str_repeat(self::LONG, 35_000)]);

        self::assertSame(['cut ?', 'nulbyte', str_repeat(self::LONG, 2000)], [$this->row('a')['last_error'], $this->row('b')['last_error'], $this->row('c')['last_error']]);
    }

    public function testAUnitLockedForAMomentIsNotTakenForLost(): void
    {
        [$a] = $this->claimed('a');
        $rival = Background::run(function (\Closure $ready): void {
            $db = static::engine()->connect();
            $db->beginTransaction();
            $this->rows("SELECT id FROM {$this->table} WHERE unit_key = 'a' FOR UPDATE", db: $db);
            $ready();
            usleep(200_000);
            $db->commit();
        });

        self::assertSame([$a->id], $this->store->settle([$a->id], 'run-1', [])->released);
        $rival->wait();
    }

    public function testItDoesNotWaitForAUnitThatIsAlreadyOfAnotherRun(): void
    {
        [$lost, $mine] = $this->claimed('a', 'b');
        $rival = static::engine()->connect();
        $rival->exec("UPDATE {$this->table} SET run_token = 'run-2' WHERE id = {$lost->id}");
        $rival->beginTransaction();
        $rival->exec("UPDATE {$this->table} SET outcome = 'theirs' WHERE id = {$lost->id}");
        $this->db->exec(static::onMySql() ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '1s'");

        $settlement = $this->store->settle([$lost->id, $mine->id], 'run-1', [$mine->id => 'boom']);
        $rival->rollBack();

        self::assertSame([[$lost->id], [$mine->id]], [$settlement->lost, $settlement->failed]);
        self::assertSame('boom', $this->row('b')['last_error']);
    }

    public function testAUnitLostWhileItIsBeingSettledStaysWithItsNewRun(): void
    {
        [$a] = $this->claimed('a');
        $rival = static::engine()->connect();
        $lose = fn() => $rival->exec("UPDATE {$this->table} SET run_token = 'run-2' WHERE id = {$a->id} AND run_token = 'run-1'");
        $connection = new RecordingConnection($this->connectionOn($this->db), static function (string $sql) use ($lose): void {
            if (! str_contains($sql, 'FOR UPDATE')) {
                $lose();
            }
        });

        $settlement = new SqlUnitStore($connection, new Dialect($connection->platform(), $this->table))->settle([$a->id], 'run-1', [$a->id => 'boom']);

        self::assertSame([[$a->id], []], [$settlement->lost, $settlement->failed]);
        self::assertSame(['run-2', null], [$this->row('a')['run_token'], $this->row('a')['last_error']]);
    }

    public function testAChunkLostAsAWholeIsSettledToo(): void
    {
        $ids = self::ids($this->claimed('a', 'b'));
        $this->db->exec("UPDATE {$this->table} SET run_token = 'run-2'");

        self::assertSame($ids, $this->store->settle($ids, 'run-1', [])->lost);
    }

    public function testTheUnitsAreLockedWhileTheyAreSettled(): void
    {
        [$a] = $this->claimed('a');
        $this->expire('a');
        $rival = Background::run(function (\Closure $ready): void {
            $db = static::engine()->connect();
            $db->beginTransaction();
            $db->exec("UPDATE {$this->table} SET run_token = 'run-2' WHERE unit_key = 'a'");
            $ready();
            usleep(200_000);
            $db->commit();
        });

        self::assertSame([$a->id], $this->store->settle([$a->id], 'run-1', [$a->id => 'boom'])->lost);
        $rival->wait();
        self::assertSame(['run-2', null], [$this->row('a')['run_token'], $this->row('a')['last_error']]);
    }

    private function storeOn(\PDO $db): SqlUnitStore
    {
        $connection = $this->connectionOn($db);

        return new SqlUnitStore($connection, new Dialect($connection->platform(), $this->table));
    }

    /** @param list<int> $excluded
     *  @return list<ClaimedUnit> */
    private function claim(string $runToken, int $size, int $floor = 1, array $excluded = []): array
    {
        return $this->store->claim('w', 'p', $runToken, 60, $size, $floor, $excluded);
    }

    private function register(string ...$keys): void
    {
        foreach ($keys as $key) { // one by one: a registration sorts by key, and here the order of the ids matters
            (void) $this->soleClaim->register($this->work, Source::iterable([$key => 'p']));
        }
    }

    /** @return list<ClaimedUnit> */
    private function claimed(string ...$keys): array
    {
        $this->register(...$keys);

        return $this->claim('run-1', 100);
    }

    /** @return array<string, mixed> */
    private function row(string $key): array
    {
        return $this->rows("SELECT * FROM {$this->table} WHERE unit_key = ?", [$key])[0];
    }

    private function id(string $key): int
    {
        return self::int($this->row($key)['id']);
    }

    private function expire(string $key): void
    {
        $this->age($key, 'leased_until');
    }

    private function age(string $key, string $column = 'last_transition_at'): void
    {
        $past = static::onMySql() ? 'UTC_TIMESTAMP(6) - INTERVAL 1000 SECOND' : "now() - interval '1000 seconds'";
        $this->db->exec("UPDATE {$this->table} SET $column = $past WHERE unit_key = " . $this->db->quote($key));
    }

    private function secondsFromNow(string $column, string $key): float
    {
        $sql = static::onMySql() ? "TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), $column) / 1e6" : "EXTRACT(EPOCH FROM $column - now())";
        $seconds = $this->rows("SELECT $sql AS s FROM {$this->table} WHERE unit_key = ?", [$key])[0]['s'];

        return is_numeric($seconds) ? (float) $seconds : throw new \LogicException("$column is null");
    }

    /** @param list<ClaimedUnit> $units
     *  @return list<string> */
    private static function keys(array $units): array
    {
        return array_column($units, 'key');
    }

    /** @param list<ClaimedUnit> $units
     *  @return non-empty-list<int> */
    private static function ids(array $units): array
    {
        $ids = array_column($units, 'id');

        return $ids !== [] ? $ids : throw new \LogicException('Nothing was claimed.');
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : throw new \LogicException('Not a number.');
    }
}
