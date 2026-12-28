<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Guarantees;

use PHPUnit\Framework\TestCase;
use SoleClaim\Tests\Guarantees\Support\Sabotage;
use SoleClaim\Tests\Guarantees\Support\Site;
use SoleClaim\Tests\Support\Engine;

/**
 * What the README promises, with real queue:work processes that die, freeze, lose the connection or have a wrong clock.
 *
 * Each scenario runs twice: with the library, and without the guard that is supposed to cover it. The second one must break.
 */
abstract class WorkersContract extends TestCase
{
    private const int UNITS = 12;
    private const array OF_THE_DEAD = ['unit-003', 'unit-004', 'unit-005'];
    private const string FIVE_HOURS_AHEAD = '+5h';
    private const string FIVE_HOURS_BEHIND = '-5h';

    /** Longer than any test: nobody may lose a unit because its lease expired. */
    private const array LONG_LEASE = ['LEASE' => '120'];

    private Site $site;

    private string $log = '';

    abstract protected static function engine(): Engine;

    protected function setUp(): void
    {
        $this->site = new Site(static::engine());
    }

    protected function tearDown(): void
    {
        $this->log = $this->site->close();
    }

    protected function onNotSuccessfulTest(\Throwable $t): never
    {
        fwrite(STDERR, "\n{$this->log}");
        parent::onNotSuccessfulTest($t);
    }

    // ---- the worker dies in the middle of a call, and the queue delivers its job again

    public function testAfterASigkillTheRedeliveredJobClosesEverything(): void
    {
        $this->killAWorkerDuringACall();

        $this->assertEverythingIsClosedOnce();
        self::assertSame(['unit-003'], $this->site->unitsCalledTwice(), 'only the call it was making is repeated');
    }

    public function testControlWithoutTheExpiryOfTheLeaseTheUnitsOfADeadWorkerNeverComeBack(): void
    {
        $this->killAWorkerDuringACall(Sabotage::NO_EXPIRY);

        self::assertSame(self::OF_THE_DEAD, $this->site->unclosed(), 'its chunk, and nothing else');
    }

    private function killAWorkerDuringACall(string $sabotage = ''): void
    {
        // As in production: timeout < retry_after.
        $env = ['SABOTAGE' => $sabotage, 'DB_QUEUE_RETRY_AFTER' => '7', 'JOB_TIMEOUT' => '6'];
        $this->site->register(self::UNITS);
        $this->site->dispatch(1, $env);
        $worker = $this->site->worker(['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env);
        $this->site->waitUntilStopped();
        self::assertSame(SIGKILL, $this->site->kill($worker));
        self::assertCount(self::UNITS - 2, $this->site->unclosed());

        $this->site->finish($this->site->worker($env));
        self::assertSame(0, $this->site->jobsInTheQueue(), 'it was the same job: nobody dispatched another one');
    }

    public function testAfterATimeoutOfTheQueueTheRedeliveredJobClosesEverything(): void
    {
        $env = ['DB_QUEUE_RETRY_AFTER' => '7', 'JOB_TIMEOUT' => '6'];
        $this->site->register(self::UNITS);
        $this->site->dispatch(1, $env);
        $worker = $this->site->worker(['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env);
        $this->site->waitUntilStopped();
        self::assertSame(SIGKILL, $this->site->finish($worker), 'this is how a worker of Laravel ends a job that takes too long');

        $this->site->finish($this->site->worker($env));
        self::assertSame(0, $this->site->jobsInTheQueue());
        $this->assertEverythingIsClosedOnce();
        self::assertSame(['unit-003'], $this->site->unitsCalledTwice());
    }

    // ---- the worker dies after writing its result, before the commit

    public function testASigkillBetweenTheWriteAndTheCommitLeavesNoHalfResult(): void
    {
        $this->killAWorkerDuringItsWrite();

        $this->assertEverythingIsClosedOnce();
    }

    public function testControlAWriteOutsideTheTransactionOfTheCloseIsRepeated(): void
    {
        $this->killAWorkerDuringItsWrite(Sabotage::SEPARATE_WRITE);

        self::assertSame(['unit-003' => 2], array_filter($this->site->effects(), static fn(int $times): bool => $times > 1));
    }

    private function killAWorkerDuringItsWrite(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage];
        $this->site->register(self::UNITS);
        $this->site->dispatch(1);
        $worker = $this->site->worker(['STOP_AT' => 'write', 'STOP_UNIT' => 'unit-003'] + $env);
        $this->site->waitUntilStopped();
        $this->site->kill($worker);
        $this->site->letTheLeaseExpire();
        $this->site->round($env);
    }

    // ---- the queue delivers a job while another worker is still running it

    public function testADoubleDeliveryRepeatsNoCall(): void
    {
        $this->deliverTwice();

        $this->assertEverythingIsClosedOnce();
        self::assertSame([], $this->site->unitsCalledTwice());
    }

    public function testControlWithoutTheLeaseADoubleDeliveryRepeatsCalls(): void
    {
        $this->deliverTwice(Sabotage::NO_LEASE);

        self::assertNotSame([], $this->site->unitsCalledTwice());
    }

    private function deliverTwice(string $sabotage = ''): void
    {
        // The queue takes the first one for dead at once: this is the same job, not another one.
        $env = ['SABOTAGE' => $sabotage, 'DB_QUEUE_RETRY_AFTER' => '1'] + self::LONG_LEASE;
        $this->site->register(self::UNITS);
        $this->site->dispatch(1);
        $first = $this->site->worker(['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env);
        $this->site->waitUntilStopped();
        $this->site->finish($this->site->worker($env));
        if ($sabotage === '') {
            self::assertCount(3, $this->site->unclosed(), 'the second delivery did the rest and left alone the chunk of the first one');
        }
        $this->site->go();
        $this->site->finish($first);
    }

    // ---- a worker that is only slow comes back when its units already belong to another

    public function testASlowWorkerThatLostItsUnitsWritesNothing(): void
    {
        $this->overtakeASlowWorker();

        $this->assertEverythingIsClosedOnce();
        self::assertNotContains('unit-001', $this->site->unitsCalledTwice(), 'what it had closed is not done again');
    }

    public function testControlWithoutTheTokenBothWorkersWriteTheirResult(): void
    {
        $this->overtakeASlowWorker(Sabotage::NO_TOKEN);

        self::assertSame(2, $this->mostWrites());
    }

    private function overtakeASlowWorker(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage];
        $this->site->register(self::UNITS);
        $this->site->dispatch(1);
        $slow = $this->site->worker(['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env);
        $this->site->waitUntilStopped();
        $this->site->letTheLeaseExpire();
        $this->site->round($env);
        self::assertSame([], $this->site->unclosed());
        $this->site->go();
        $this->site->finish($slow);
    }

    // ---- one host has a wrong clock

    public function testAWorkerFiveHoursAheadRepeatsNoCallOfALiveOne(): void
    {
        $this->receiveALiveJobFiveHoursAhead();

        $this->assertEverythingIsClosedOnce();
        self::assertSame([], $this->site->unitsCalledTwice());
    }

    public function testControlWithTheClockOfPhpAWorkerFiveHoursAheadRepeatsCalls(): void
    {
        $this->receiveALiveJobFiveHoursAhead(Sabotage::PHP_CLOCK);

        self::assertNotSame([], $this->site->unitsCalledTwice());
    }

    private function receiveALiveJobFiveHoursAhead(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage] + self::LONG_LEASE;
        $this->site->register(self::UNITS);
        $this->site->dispatch(1);
        $first = $this->site->worker(['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env);
        $this->site->waitUntilStopped();
        // For its clock, retry_after has passed: the database queue gives it the job that the first one is running.
        $this->site->finish($this->site->worker($env, clock: self::FIVE_HOURS_AHEAD));
        self::assertEqualsWithDelta(5 * 3600, $this->site->clockOfTheLastCall(), 60);
        $this->site->go();
        $this->site->finish($first);
    }

    public function testTheUnitsOfAWorkerThatDiesFiveHoursAheadComeBackOnTime(): void
    {
        $this->killAWorkerFiveHoursAhead();

        $this->assertEverythingIsClosedOnce();
    }

    public function testControlWithTheClockOfPhpTheUnitsOfAWorkerThatDiesFiveHoursAheadDoNotComeBack(): void
    {
        $this->killAWorkerFiveHoursAhead(Sabotage::PHP_CLOCK);

        self::assertSame(self::OF_THE_DEAD, $this->site->unclosed(), 'its chunk, and nothing else');
    }

    private function killAWorkerFiveHoursAhead(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage];
        $this->site->register(self::UNITS);
        $this->site->dispatch(1);
        $worker = $this->site->worker(['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env, clock: self::FIVE_HOURS_AHEAD);
        $this->site->waitUntilStopped();
        self::assertEqualsWithDelta(5 * 3600, $this->site->clockOfTheLastCall(), 60);
        $this->site->kill($worker);
        $this->site->letTheLeaseExpire();
        $this->site->round($env);
    }

    public function testNobodyTakesTheUnitsOfALiveProcessFiveHoursBehind(): void
    {
        $this->workFiveHoursBehind();

        $this->assertEverythingIsClosedOnce();
        self::assertSame([], $this->site->unitsCalledTwice());
    }

    public function testControlWithTheClockOfPhpTheUnitsOfAProcessFiveHoursBehindAreTaken(): void
    {
        $this->workFiveHoursBehind(Sabotage::PHP_CLOCK);

        self::assertNotSame([], $this->site->unitsCalledTwice());
    }

    private function workFiveHoursBehind(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage] + self::LONG_LEASE;
        $this->site->register(self::UNITS);
        // Without the queue: a worker that is behind does not see the jobs of the database queue, they are in its future.
        $behind = $this->site->start(['app:deliver'], ['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env, clock: self::FIVE_HOURS_BEHIND);
        $this->site->waitUntilStopped();
        self::assertEqualsWithDelta(-5 * 3600, $this->site->clockOfTheLastCall(), 60);
        $this->site->round($env);
        $this->site->go();
        $this->site->finish($behind);
    }

    // ---- the connection is cut

    public function testAWorkerThatLosesItsConnectionDuringACallKeepsItsUnits(): void
    {
        $this->cutTheConnectionDuringACall();

        $this->assertEverythingIsClosedOnce();
        self::assertSame([], $this->site->unitsCalledTwice());
    }

    /** With a lock of the session (GET_LOCK, pg_advisory_lock) in place of the lease. */
    public function testControlALockOfTheSessionIsLostWithTheConnection(): void
    {
        $this->cutTheConnectionDuringACall(Sabotage::SESSION_LOCK);

        self::assertNotSame([], $this->site->unitsCalledTwice());
    }

    private function cutTheConnectionDuringACall(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage] + self::LONG_LEASE;
        $this->site->register(self::UNITS);
        $this->site->dispatch(1);
        $first = $this->site->worker(['STOP_AT' => 'call', 'STOP_UNIT' => 'unit-003'] + $env);
        $session = $this->site->waitUntilStopped();
        if ($sabotage === Sabotage::SESSION_LOCK) {
            $this->site->round($env);
            self::assertSame([], $this->site->unitsCalledTwice(), 'while the connection lives, the lock works');
        }
        $this->site->cutSession($session);
        $this->site->round($env);
        $this->site->go();
        $this->site->finish($first);
        $this->site->round($env);
    }

    public function testACommitWhoseAnswerIsLostIsNeitherRepeatedNorForgotten(): void
    {
        $this->loseTheAnswerOfACommit();

        $this->assertEverythingIsClosedOnce();
        self::assertSame([], $this->site->unitsCalledTwice());
    }

    public function testControlRepeatingTheCloseWhenTheAnswerIsLostDuplicatesTheResult(): void
    {
        $this->loseTheAnswerOfACommit(Sabotage::REPEATED_CLOSE);

        self::assertSame(2, $this->site->effects()['unit-003'] ?? 0);
    }

    private function loseTheAnswerOfACommit(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage];
        $this->site->register(self::UNITS);
        $this->site->dispatch(1);
        $worker = $this->site->worker(['STOP_AT' => 'commit', 'STOP_UNIT' => 'unit-003'] + $env + $this->site->throughAProxy());
        $this->site->finish($worker);
        self::assertTrue($this->site->answerWasLost());
        self::assertNotContains('unit-003', $this->site->unclosed(), 'the engine did commit it');
        $this->site->letTheLeaseExpire();
        $this->site->round($env);
    }

    // ---- a unit kills every worker that touches it

    public function testAUnitThatKillsItsWorkerEndsUpAlone(): void
    {
        $this->poison();

        self::assertSame(['unit-001'], $this->site->unclosed());
        self::assertSame(1, $this->mostWrites());
    }

    public function testControlWithoutTheCountOfClaimsAUnitThatKillsItsWorkerBlocksTheRest(): void
    {
        $this->poison(Sabotage::NO_COUNT);

        self::assertCount(8, $this->site->unclosed());
    }

    private function poison(string $sabotage = ''): void
    {
        $env = ['SABOTAGE' => $sabotage, 'CHUNK' => '8'];
        $this->site->register(8);
        for ($round = 1; $round <= 5; $round++) {
            self::assertSame(SIGKILL, $this->site->round(['STOP_AT' => 'poison', 'STOP_UNIT' => 'unit-001'] + $env), "round $round");
            $this->site->letTheLeaseExpire();
        }
    }

    // ---- everything at once

    public function testSixWorkersThatKeepBeingKilledCloseEverythingOnce(): void
    {
        $kills = $this->killWorkersAtRandom(300);

        self::assertSame([], $this->site->unclosed());
        self::assertCount(300, $this->site->effects());
        self::assertSame(1, $this->mostWrites());
        fwrite(STDERR, sprintf("\n[%s] 300 units, %d workers killed: 0 closed twice, 0 not closed, %d called twice\n", static::engine()->value, $kills, count($this->site->unitsCalledTwice())));
    }

    public function testControlTheSameKillsDuplicateResultsWrittenOutsideTheClose(): void
    {
        $this->killWorkersAtRandom(300, Sabotage::SEPARATE_WRITE);

        self::assertGreaterThan(1, $this->mostWrites());
    }

    private function killWorkersAtRandom(int $units, string $sabotage = ''): int
    {
        $env = ['SABOTAGE' => $sabotage, 'WRITE_MS' => '60'];
        $this->site->register($units);
        $this->site->dispatch(200);
        $workers = array_map(fn(): int => $this->site->worker($env, jobs: 1000), range(1, 6));
        $kills = 0;
        for ($round = 0; count($this->site->unclosed()) > $units / 10; $round++) {
            self::assertLessThan(150, $round, 'it takes about 10');
            usleep(400_000);
            $victim = array_rand($workers);
            $kills += (int) ($this->site->kill($workers[$victim]) === SIGKILL);
            $workers[$victim] = $this->site->worker($env, jobs: 1000);
        }
        self::assertGreaterThanOrEqual(5, $kills);
        // What was left in the queue ran while the last units still belonged to the dead: this is the next scheduled task.
        $this->site->letTheLeaseExpire();
        $this->site->dispatch(6);
        for ($i = 0; $i < 20 && $this->site->unclosed() !== []; $i++) {
            usleep(500_000);
        }

        return $kills;
    }

    // ----

    private function mostWrites(): int
    {
        return max([0, ...array_values($this->site->effects())]);
    }

    private function assertEverythingIsClosedOnce(): void
    {
        self::assertSame([], $this->site->unclosed());
        self::assertCount(self::UNITS, $this->site->effects());
        self::assertSame(1, $this->mostWrites());
    }
}
