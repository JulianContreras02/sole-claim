<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Contract;

use Psr\Log\AbstractLogger;
use SoleClaim\ClaimablePartition;
use SoleClaim\Event\UnitsReclaimed;
use SoleClaim\Event\UnitsStartedFailing;
use SoleClaim\InvalidUsage;
use SoleClaim\PartitionStatus;
use SoleClaim\RunResult;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Support\Events;
use SoleClaim\Tests\Support\Log;
use SoleClaim\Tests\Support\StoreTestCase;
use SoleClaim\Unit;
use SoleClaim\UnsafeTimings;
use SoleClaim\Workload;

abstract class RunContract extends StoreTestCase
{
    private Log $log;

    private Events $events;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listen(new Events());
    }

    protected function tearDown(): void
    {
        pcntl_alarm(0);
    }

    // ---- the normal cycle

    public function testItHandsOutEveryUnitOfThePartitionInChunks(): void
    {
        $this->register('a', 'b', 'c', 'd', 'e');
        (void) $this->soleClaim->register($this->work(2), Source::iterable(['elsewhere' => 'q']));
        $chunks = [];

        $result = $this->process(function (array $units) use (&$chunks): void {
            $chunks[] = self::keys($units);
            foreach ($units as $unit) {
                self::assertTrue($unit->complete('done', fn() => $this->effect(ord($unit->key))));
            }
        }, chunkSize: 2);

        self::assertSame([['a', 'b'], ['c', 'd'], ['e']], $chunks);
        self::assertEquals(new RunResult(5, 5, 0, 0, 0), $result);
        self::assertSame([97, 98, 99, 100, 101], $this->effects());
        self::assertSame([[], []], [$this->log->records, $this->events->seen], 'a normal run is silent');
    }

    public function testAUnitKnowsItsKeyItsAttemptAndItsIdempotencyKey(): void
    {
        $this->register('a');
        $this->db->exec("UPDATE {$this->table} SET times_claimed = 2");

        $this->process(static function (array $units): void {
            self::assertSame(['a', 3, hash('sha256', "w\0a")], [$units[0]->key, $units[0]->timesClaimed, $units[0]->idempotencyKey]);
            self::assertTrue($units[0]->completeWithoutWriting('done'));
        });
    }

    public function testNothingToDoIsNotAnError(): void
    {
        self::assertEquals(new RunResult(0, 0, 0, 0, 0), $this->process(static fn() => self::fail('There is nothing to do.')));
    }

    public function testNoChunkStartsAfterTheBudgetAndASlowOneIsReported(): void
    {
        $this->register('a', 'b');
        $work = new Workload('w', chunkSize: 1, worstChunkSeconds: 1, leaseSeconds: 5);

        $result = $this->soleClaim->run($work, 'p', budgetSeconds: 1, work: static function (array $units): void {
            usleep(1_100_000);
            self::assertTrue($units[0]->completeWithoutWriting('done'));
        });

        self::assertSame(1, $result->claimed);
        $context = $this->log->context('longer than worstChunkSeconds');
        self::assertIsArray($context);
        self::assertSame(['w', 'p', 1], [$context['workload'], $context['partition'], $context['worstChunkSeconds']]);
        self::assertEqualsWithDelta(1.15, $context['seconds'], 0.15);
    }

    // ---- failures

    public function testAFailedUnitIsNotClaimedAgainByTheSameRun(): void
    {
        $this->register('a', 'bad', 'c');

        $result = $this->process(self::failing('bad'), chunkSize: 1);

        self::assertEquals(new RunResult(3, 2, 1, 0, 0), $result);
        self::assertSame(['a' => 'completed', 'bad' => 'pending', 'c' => 'completed'], $this->states());
        self::assertEquals(new RunResult(1, 0, 1, 0, 0), $this->process(self::failing('bad')), 'but the next run tries again');
    }

    public function testStoppingAfterAFailureReleasesTheRestWithoutBlame(): void
    {
        foreach ([false, true] as $throws) {
            $this->db->exec("DELETE FROM {$this->table}");
            $this->register('a', 'b', 'c');
            $down = new \RuntimeException('The other side is down');
            $wrapped = new \LogicException('wrapped', 0, $down);
            try {
                $result = $this->process(static function (array $units) use ($down, $throws, $wrapped): void {
                    self::assertTrue($units[0]->completeWithoutWriting('done'));
                    $units[1]->fail($down);
                    if ($throws) {
                        throw $wrapped;
                    }
                });
                self::assertFalse($throws);
                self::assertEquals(new RunResult(3, 1, 1, 1, 0), $result);
            } catch (\LogicException $e) {
                self::assertSame($wrapped, $e);
                self::assertSame(3, $this->log->context('ended by an exception')['claimed'] ?? null);
            }
            self::assertSame(['a' => null, 'b' => 'The other side is down', 'c' => null], $this->errors());
            self::assertSame(['c'], $this->log->context('released')['units'] ?? null);
        }
    }

    public function testAnExceptionThatLeavesCompleteBlamesThatUnitOnly(): void
    {
        $this->register('a', 'b', 'c');
        $boom = new \RuntimeException('boom');

        self::assertSame($boom, $this->thrownBy(static function (array $units) use ($boom): void {
            self::assertTrue($units[0]->completeWithoutWriting('done'));
            (void) $units[1]->complete('done', static fn() => throw $boom);
        }));
        self::assertSame(['a' => null, 'b' => 'boom', 'c' => null], $this->errors());
        self::assertSame(['a' => 'completed', 'b' => 'pending', 'c' => 'pending'], $this->states());
    }

    public function testAnExceptionOfCompleteThatWasHandledBlamesNobodyLater(): void
    {
        $this->register('a', 'b');
        $later = new \RuntimeException('later');

        self::assertSame($later, $this->thrownBy(static function (array $units) use ($later): void {
            try {
                (void) $units[0]->complete('done', static fn() => throw new \RuntimeException('first try'));
            } catch (\RuntimeException) {
                self::assertTrue($units[0]->completeWithoutWriting('done'));
            }
            throw $later;
        }));
        self::assertSame(['a' => null, 'b' => 'later'], $this->errors());
    }

    public function testAnyOtherExceptionBlamesEveryOpenUnitAndArrivesUntouched(): void
    {
        $this->register('a', 'b', 'c');
        $error = new \Error(''); // no message: the class says more than nothing

        self::assertSame($error, $this->thrownBy(static function (array $units) use ($error): void {
            self::assertTrue($units[0]->completeWithoutWriting('done'));
            $units[1]->fail('its own reason');
            throw $error;
        }));
        self::assertSame(['a' => null, 'b' => 'its own reason', 'c' => 'Error'], $this->errors());
    }

    public function testTheLastReasonCounts(): void
    {
        $this->register('a');
        $this->process(static function (array $units): void {
            $units[0]->fail('first');
            $units[0]->fail(new \RuntimeException('second'));
        });

        self::assertSame(['a' => 'second'], $this->errors());
    }

    public function testFailingAClosedUnitChangesNothingAndIsLogged(): void
    {
        $this->register('a');

        $result = $this->process(static function (array $units): void {
            self::assertTrue($units[0]->completeWithoutWriting('done'));
            $units[0]->fail('too late');
        });

        self::assertEquals(new RunResult(1, 1, 0, 0, 0), $result);
        self::assertSame(['a' => null], $this->errors());
        self::assertSame(['a'], $this->log->context('already completed')['units'] ?? null);
    }

    public function testAForgottenUnitIsAMistakeWithAName(): void
    {
        $this->register('a', 'b', 'c');

        $e = $this->thrownBy(static function (array $units): void {
            self::assertTrue($units[0]->completeWithoutWriting('done'));
        });

        self::assertInstanceOf(InvalidUsage::class, $e);
        self::assertStringContainsString('without resolving 2 of 3 units (b, c)', $e->getMessage());
        self::assertSame(['a' => null, 'b' => 'The work returned without resolving this unit.', 'c' => 'The work returned without resolving this unit.'], $this->errors());
    }

    public function testAUnitForgottenNextToAFailedOneIsLogged(): void
    {
        $this->register('a', 'b');

        $this->process(static function (array $units): void {
            $units[0]->fail('boom');
        });

        self::assertSame(['b'], $this->log->context('released')['units'] ?? null);
    }

    public function testATransactionLeftOpenIsUndoneAndReported(): void
    {
        $this->register('a', 'b');

        $e = $this->thrownBy(function (array $units): void {
            $this->db->beginTransaction();
            self::assertTrue($units[0]->complete('done', fn() => $this->effect(1)));
            $units[1]->fail('boom');
        });

        self::assertInstanceOf(InvalidUsage::class, $e);
        self::assertStringContainsString('with a transaction still open', $e->getMessage());
        self::assertSame(['a' => 'The work returned with a transaction still open.', 'b' => 'boom'], $this->errors());
        self::assertSame([[], false], [$this->effects(), $this->db->inTransaction()]);
    }

    public function testACloseThatTheUserRolledBackIsNotCounted(): void
    {
        $this->register('a');

        $e = $this->thrownBy(function (array $units): void {
            $this->db->beginTransaction();
            self::assertTrue($units[0]->completeWithoutWriting('done'));
            $this->db->rollBack();
        });

        self::assertInstanceOf(InvalidUsage::class, $e);
        self::assertStringContainsString('the transaction around those calls was rolled back', $e->getMessage());
        self::assertSame(['a' => 'pending'], $this->states());
    }

    public function testAnExceptionInsideATransactionOfTheUserLeavesNothingBehind(): void
    {
        $this->register('a');
        $boom = new \RuntimeException('boom');

        self::assertSame($boom, $this->thrownBy(function (array $units) use ($boom): void {
            $this->db->beginTransaction();
            self::assertTrue($units[0]->complete('done', fn() => $this->effect(1)));
            throw $boom;
        }));
        self::assertSame([['a' => 'boom'], [], false], [$this->errors(), $this->effects(), $this->db->inTransaction()]);
    }

    public function testAUnitCannotBeUsedAfterItsChunk(): void
    {
        $this->register('a');
        $kept = null;
        $this->process(static function (array $units) use (&$kept): void {
            $kept = $units[0];
            $units[0]->fail('boom');
        });
        self::assertInstanceOf(Unit::class, $kept);

        foreach ([static fn(): bool => $kept->completeWithoutWriting('done'), static fn() => $kept->fail('again')] as $use) {
            try {
                $use();
                self::fail('It must throw.');
            } catch (InvalidUsage $e) {
                self::assertStringContainsString('Unit "a" was used after its chunk ended', $e->getMessage());
            }
        }
    }

    // ---- lost units

    public function testALostUnitIsCountedAndLoggedAndTheRestIsReleased(): void
    {
        $this->register('a', 'b');

        $result = $this->process(function (array $units): void {
            $this->db->exec("UPDATE {$this->table} SET run_token = 'another run' WHERE unit_key = 'a'");
            self::assertFalse($units[0]->complete('done', fn() => $this->effect(1)));
        });

        self::assertEquals(new RunResult(2, 0, 0, 1, 1), $result);
        self::assertSame([], $this->effects());
        self::assertSame(['a'], $this->log->context('lost')['units'] ?? null);
        self::assertSame(['a' => null, 'b' => null], $this->errors());
    }

    /** Its external call was already repeated once: this run must not repeat it again and again. */
    public function testALostUnitIsNotClaimedAgainByTheSameRun(): void
    {
        $this->register('a');
        $calls = 0;

        $result = $this->soleClaim->run($this->work(), 'p', budgetSeconds: 1, work: function (array $units) use (&$calls): void {
            $calls++;
            $this->db->exec("UPDATE {$this->table} SET run_token = NULL, leased_until = NULL");
            self::assertFalse($units[0]->completeWithoutWriting('done'));
        });

        self::assertSame(1, $calls);
        self::assertEquals(new RunResult(1, 0, 0, 0, 1), $result);
    }

    public function testLostUnitsAddUp(): void
    {
        $this->register('a', 'b');

        $result = $this->process(function (array $units): void {
            $this->db->exec("UPDATE {$this->table} SET run_token = 'another run' WHERE unit_key = '{$units[0]->key}'");
            self::assertFalse($units[0]->completeWithoutWriting('done'));
        }, chunkSize: 1);

        self::assertEquals(new RunResult(2, 0, 0, 0, 2), $result);
    }

    // ---- fairness and size of the chunks

    public function testUnitsThatAlwaysFailDoNotStarveTheHealthyOnes(): void
    {
        $healthy = array_map(static fn(int $i): string => sprintf('ok%02d', $i), range(1, 50));
        $this->register(...$healthy);
        $this->db->exec("UPDATE {$this->table} SET times_claimed = 5");
        foreach (['bad1', 'bad2'] as $poison) { // a new one before every run
            $this->register($poison);
            $this->process(static function (array $units): void {
                foreach ($units as $unit) {
                    if (str_starts_with($unit->key, 'bad')) {
                        $unit->fail('boom');
                    } else {
                        self::assertTrue($unit->completeWithoutWriting('done'));
                    }
                }
            });
        }

        self::assertSame(['bad1' => 'pending', 'bad2' => 'pending'], array_filter($this->states(), static fn(mixed $state): bool => $state === 'pending'));
    }

    public function testChunksGrowBackAfterASuccess(): void
    {
        $this->register(...array_map(static fn(int $i): string => sprintf('u%02d', $i), range(1, 20)));
        $this->db->exec("UPDATE {$this->table} SET times_claimed = 10");
        $sizes = [];

        $this->process(static function (array $units) use (&$sizes): void {
            $sizes[] = count($units);
            foreach ($units as $unit) {
                if (count($sizes) === 3) {
                    $unit->fail('a chunk where nothing works');
                } else {
                    self::assertTrue($unit->completeWithoutWriting('done'));
                }
            }
        }, chunkSize: 6);

        self::assertSame([1, 2, 4, 4, 6, 3], $sizes);
    }

    public function testARunThatOnlyFailsStopsAtTenThousand(): void
    {
        (void) $this->soleClaim->register($this->work(), Source::iterable(array_fill_keys(range(1, 10_500), 'p')));

        $result = $this->process(static function (array $units): void {
            foreach ($units as $unit) {
                $unit->fail('boom');
            }
        }, chunkSize: 1000);

        self::assertEquals(new RunResult(10_000, 0, 10_000, 0, 0), $result);
    }

    // ---- events

    public function testReclaimedUnitsAreAnnouncedBeforeTheWork(): void
    {
        $this->register('a', 'b');
        $past = static::onMySql() ? 'UTC_TIMESTAMP(6) - INTERVAL 9 SECOND' : "now() - interval '9 seconds'";
        $this->db->exec("UPDATE {$this->table} SET leased_until = $past, times_claimed = 0 WHERE unit_key = 'b'");

        $this->process(function (array $units): void {
            self::assertEquals([new UnitsReclaimed('w', 'p', ['b'])], $this->events->seen);
            foreach ($units as $unit) {
                self::assertTrue($unit->completeWithoutWriting('done'));
            }
        });
        self::assertCount(1, $this->events->seen);
    }

    public function testOnlyFirstFailuresAreAnnouncedOncePerError(): void
    {
        $this->register('a', 'b', 'c');
        $fail = static function (array $units): void {
            foreach ($units as $unit) {
                $unit->fail($unit->key === 'b' ? '500' : 'down');
            }
        };
        $this->process($fail);
        $this->process($fail);

        self::assertEquals([new UnitsStartedFailing('w', 'p', ['a', 'c'], 'down'), new UnitsStartedFailing('w', 'p', ['b'], '500')], $this->events->seen);
    }

    public function testAListenerSeesCommittedDataAndCannotBreakTheRun(): void
    {
        $boom = new \RuntimeException('broken listener');
        $this->listen(new Events(function () use ($boom): void {
            self::assertFalse($this->db->inTransaction());
            throw $boom;
        }));
        $this->register('a', 'b');

        self::assertEquals(new RunResult(2, 1, 1, 0, 0), $this->process(self::failing('a'), chunkSize: 1));
        self::assertSame($boom, $this->log->context('A listener of ' . UnitsStartedFailing::class . ' threw')['exception'] ?? null);
    }

    public function testALoggerThatFailsNeverHidesTheResultOrTheError(): void
    {
        $this->register('a', 'b');
        $logger = new class extends AbstractLogger {
            public int $calls = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->calls++;
                throw new \RuntimeException('disk full');
            }
        };
        $soleClaim = SoleClaim::usingPdo($this->db, $this->table, $logger);

        $result = $soleClaim->run($this->work(), 'p', 60, static fn(array $units) => $units[0]->fail('boom')); // "b" is released, and logged
        self::assertEquals(new RunResult(2, 0, 1, 1, 0), $result);
        self::assertSame(1, $logger->calls);

        $boom = new \DomainException('boom');
        try {
            $soleClaim->run($this->work(), 'p', 60, static fn() => throw $boom);
            self::fail('It must throw.');
        } catch (\DomainException $e) {
            self::assertSame($boom, $e);
        }
        self::assertSame(2, $logger->calls);
    }

    public function testNobodyHasToListen(): void
    {
        $this->register('a', 'b', 'c');
        $past = static::onMySql() ? 'UTC_TIMESTAMP(6) - INTERVAL 9 SECOND' : "now() - interval '9 seconds'";
        $this->db->exec("UPDATE {$this->table} SET leased_until = $past WHERE unit_key = 'b'");

        $result = SoleClaim::usingPdo($this->db, $this->table)->run($this->work(), 'p', 60, static fn(array $units) => $units[0]->fail('boom'));

        self::assertEquals(new RunResult(3, 0, 1, 2, 0), $result);

        SoleClaim::usingPdo($this->db, $this->table, $this->log)->run($this->work(), 'p', 60, static fn(array $units) => array_walk($units, static fn(Unit $unit) => $unit->fail('boom')));
        self::assertNull($this->log->context('listener'));
    }

    /** Some applications set this option, and the driver then returns every number as a text. */
    public function testItWorksWhenTheConnectionReturnsOnlyTexts(): void
    {
        $this->register('a', 'b');
        $soleClaim = SoleClaim::usingPdo(static::engine()->connect([\PDO::ATTR_STRINGIFY_FETCHES => true]), $this->table);

        self::assertEquals([new ClaimablePartition('p', 2)], $soleClaim->claimable($this->work()));
        self::assertEquals(new RunResult(2, 1, 1, 0, 0), $soleClaim->run($this->work(), 'p', 60, self::failing('a')));
        self::assertEquals([new PartitionStatus('p', 1, 0, 0, 1, 0, null)], $soleClaim->status($this->work()));
        self::assertSame(1, $soleClaim->register($this->work(), Source::iterable(['a' => 'p', 'c' => 'p']))->registered);
    }

    // ---- before starting

    public function testItRefusesToStartIfTheProcessWouldBeKilledHalfway(): void
    {
        $this->register('a');
        pcntl_alarm(20);
        try {
            $this->soleClaim->run($this->work(), 'p', budgetSeconds: 10, work: static fn() => self::fail('It must not start.'));
            self::fail('It must throw.');
        } catch (UnsafeTimings $e) {
            self::assertStringContainsString('budgetSeconds (10) + worstChunkSeconds (10) must be less than the 20 s left', $e->getMessage());
        }
        self::assertEqualsWithDelta(20, pcntl_alarm(21), 1, 'the alarm of the process is still set');
        self::assertEquals([['times_claimed' => 0]], $this->rows("SELECT times_claimed FROM {$this->table}"));

        $this->soleClaim->run($this->work(), 'p', budgetSeconds: 10, work: self::failing('a'));
        self::assertEqualsWithDelta(21, pcntl_alarm(0), 1);
    }

    /** The alarm can only be read by setting it again, in whole seconds. */
    public function testManyShortRunsDoNotPostponeTheAlarm(): void
    {
        pcntl_alarm(20);
        for ($i = 0; $i < 6; $i++) {
            $this->soleClaim->run($this->work(), 'empty', 1, static fn() => null);
            usleep(400_000);
        }
        $this->soleClaim->run($this->work(), 'empty', 1, static fn() => null);

        self::assertLessThanOrEqual(18, pcntl_alarm(0), '2.4 s went by');

        pcntl_alarm(40);
        $this->soleClaim->run($this->work(), 'empty', 1, static fn() => null);
        self::assertEqualsWithDelta(40, pcntl_alarm(0), 1, 'and another alarm is respected');
    }

    public function testAnAlarmAboutToRingIsNotCancelled(): void
    {
        pcntl_alarm(2);
        foreach ([850_000, 500_000, 350_000] as $microseconds) { // each run rounds what is left; in the last one, to zero
            usleep($microseconds);
            try {
                $this->soleClaim->run($this->work(), 'empty', 1, static fn() => null);
                self::fail('It must throw.');
            } catch (UnsafeTimings) {
            }
        }

        self::assertSame(1, pcntl_alarm(0));
    }

    public function testItRefusesToStartInsideATransaction(): void
    {
        $this->register('a');
        $this->db->beginTransaction();

        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('run() was called inside an open transaction');
        try {
            $this->process(static fn() => self::fail('It must not start.'));
        } finally {
            self::assertSame([], $this->log->records, 'nothing was claimed, so there is nothing to tell');
        }
    }

    public function testABudgetOfNothingIsRejected(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('budgetSeconds must be 1 or more; 0 given');

        $this->soleClaim->run($this->work(), 'p', budgetSeconds: 0, work: static fn() => null); // @phpstan-ignore argument.type (the mistake under test)
    }

    // ---- when the database goes away

    public function testIfTheChunkCannotBeSettledTheErrorOfTheWorkStillArrives(): void
    {
        $this->register('a');
        $boom = new \RuntimeException('boom');

        self::assertSame($boom, $this->thrownBy(function () use ($boom): void {
            $this->killOwnSession();
            throw $boom;
        }));
        self::assertInstanceOf(\PDOException::class, $this->log->context('could not be settled')['exception'] ?? null);
    }

    public function testIfTheChunkCannotBeSettledTheRunSaysSo(): void
    {
        $this->register('a');

        self::assertInstanceOf(\PDOException::class, $this->thrownBy(function (array $units): void {
            $units[0]->fail('boom');
            $this->killOwnSession();
        }));
    }

    private function killOwnSession(): void
    {
        $id = $this->rows(static::onMySql() ? 'SELECT CONNECTION_ID() AS id' : 'SELECT pg_backend_pid() AS id')[0]['id'];
        self::assertIsInt($id);
        $this->rows(static::onMySql() ? "KILL $id" : "SELECT pg_terminate_backend($id)", db: static::engine()->connect());
        usleep(50_000);
    }

    private function listen(Events $events): void
    {
        $this->log = new Log();
        $this->events = $events;
        $this->soleClaim = SoleClaim::usingPdo($this->db, $this->table, $this->log, $events);
    }

    /** @param int<1, 1000> $chunkSize */
    private function work(int $chunkSize = 10): Workload
    {
        return new Workload('w', $chunkSize, worstChunkSeconds: 10, leaseSeconds: 60);
    }

    /**
     * @param callable(non-empty-list<Unit>): mixed $work
     * @param int<1, 1000>                          $chunkSize
     */
    private function process(callable $work, int $chunkSize = 10): RunResult
    {
        return $this->soleClaim->run($this->work($chunkSize), 'p', budgetSeconds: 60, work: $work);
    }

    /** @param callable(non-empty-list<Unit>): mixed $work */
    private function thrownBy(callable $work): \Throwable
    {
        try {
            $this->process($work);
        } catch (\Throwable $e) {
            return $e;
        }
        self::fail('It must throw.');
    }

    /** @return \Closure(non-empty-list<Unit>): void */
    private static function failing(string $bad): \Closure
    {
        return static function (array $units) use ($bad): void {
            foreach ($units as $unit) {
                if ($unit->key === $bad) {
                    $unit->fail('boom');
                } else {
                    self::assertTrue($unit->completeWithoutWriting('done'));
                }
            }
        };
    }

    private function register(string ...$keys): void
    {
        (void) $this->soleClaim->register($this->work(), Source::iterable(array_fill_keys($keys, 'p')));
    }

    /** @return array<array-key, mixed> */
    private function states(): array
    {
        return array_column($this->rows("SELECT unit_key, state FROM {$this->table} WHERE partition_key = 'p' ORDER BY unit_key"), 'state', 'unit_key');
    }

    /** @return array<array-key, mixed> */
    private function errors(): array
    {
        return array_column($this->rows("SELECT unit_key, last_error FROM {$this->table} ORDER BY unit_key"), 'last_error', 'unit_key');
    }

    /** @param list<Unit> $units
     *  @return list<string> */
    private static function keys(array $units): array
    {
        return array_column($units, 'key');
    }
}
