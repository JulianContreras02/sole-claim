<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Guarantees;

use SoleClaim\Internal\PdoSession;
use SoleClaim\Internal\SqlConnection;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Guarantees\Support\Sabotage;
use SoleClaim\Tests\Support\EngineTestCase;
use SoleClaim\Workload;

/**
 * Eight processes register the same 800 units at once and then compete for them in chunks of ten. All of them live for the
 * whole test and start each round together: starting them every time would leave no race.
 */
abstract class RaceContract extends EngineTestCase
{
    private const int PROCESSES = 8;
    private const int UNITS = 800;

    public function testEveryUnitIsRegisteredOnceAndHandedToOneRunOnly(): void
    {
        $rounds = $this->race(100);
        self::assertCount(100, $rounds);
        foreach ($rounds as $round => ['registered' => $registered, 'handed' => $handed, 'completed' => $completed]) {
            self::assertSame(self::UNITS, array_sum($registered), "round $round: registered");
            self::assertCount(self::UNITS, array_merge(...$handed), "round $round: handed");
            self::assertCount(self::UNITS, array_unique(array_merge(...$handed)), "round $round: different units handed");
            self::assertSame(self::UNITS, array_sum($completed), "round $round: completed");
            self::assertGreaterThanOrEqual(2, count(array_filter($handed)), "round $round: a single process took everything, so there was no race");
        }
        $winners = array_map(static fn(array $round): int => count(array_filter($round['handed'])), $rounds);
        $this->say(sprintf('%d rounds of %d units: 0 handed twice, %d to %d processes with units in each round', count($rounds), self::UNITS, min([self::PROCESSES, ...$winners]), max([0, ...$winners])));
    }

    public function testWithoutTheLeaseThisSameRaceHandsUnitsTwice(): void
    {
        $twice = 0;
        foreach ($this->race(10, Sabotage::NO_LEASE) as ['handed' => $handed]) {
            $twice += count(array_merge(...$handed)) - count(array_unique(array_merge(...$handed)));
        }

        self::assertGreaterThan(0, $twice);
        $this->say("control without the lease: $twice units handed twice in 10 rounds");
    }

    /**
     * @param positive-int $rounds
     *
     * @return list<array{registered: list<int>, handed: list<list<string>>, completed: list<int>}> by round, and in it by process
     */
    private function race(int $rounds, ?string $sabotage = null): array
    {
        $pipes = [];
        for ($i = 0; $i < self::PROCESSES; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pair === false || $pid === -1) {
                throw new \RuntimeException('Cannot start another process.');
            }
            if ($pid === 0) {
                // A copy kept open here would hide from the others that the test has finished.
                array_map(fclose(...), [...$pipes, $pair[0]]);
                $this->compete($pair[1], $sabotage);
            }
            fclose($pair[1]);
            $pipes[$pid] = $pair[0];
        }
        $results = [];
        try {
            for ($round = 0; $round < $rounds; $round++) {
                foreach ($pipes as $pipe) {
                    fwrite($pipe, "$round\n");
                }
                $registered = $handed = $completed = [];
                foreach ($pipes as $pipe) {
                    $line = fgets($pipe);
                    /** @var array{int, list<string>, int} $answer */
                    $answer = $line === false ? throw new \RuntimeException('A process died: see its error above.') : unserialize((string) base64_decode($line, true));
                    [$registered[], $handed[], $completed[]] = $answer;
                }
                $results[] = ['registered' => $registered, 'handed' => $handed, 'completed' => $completed];
            }
        } finally {
            foreach ($pipes as $pid => $pipe) {
                fclose($pipe);
                pcntl_waitpid($pid, $status);
            }
        }

        return $results;
    }

    /** @param resource $pipe */
    private function compete($pipe, ?string $sabotage): never
    {
        try {
            $connection = new SqlConnection(new PdoSession(static::engine()->connect()));
            $soleClaim = new SoleClaim($sabotage === null ? $connection : new Sabotage($connection, $sabotage), $this->table);
            $units = array_fill_keys(array_map(static fn(int $i): string => "unit-$i", range(1, self::UNITS)), 'p');
            while (($round = fgets($pipe)) !== false) {
                $workload = new Workload('race-' . trim($round), chunkSize: 10, worstChunkSeconds: 20, leaseSeconds: 60);
                $registered = $soleClaim->register($workload, Source::iterable($units))->registered;
                $handed = [];
                $completed = 0;
                do {
                    $completed += $soleClaim->run($workload, 'p', 60, static function (array $chunk) use (&$handed): void {
                        foreach ($chunk as $unit) {
                            $handed[] = $unit->key;
                        }
                        foreach ($chunk as $unit) {
                            (void) $unit->completeWithoutWriting('done');
                        }
                    })->completed;
                } while ($soleClaim->claimable($workload) !== []); // a run may find every unit locked by the others
                fwrite($pipe, base64_encode(serialize([$registered, $handed, $completed])) . "\n");
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, $e . "\n");
        }
        // Without destructors: they would close the connection inherited from the test.
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    private function say(string $line): void
    {
        fwrite(STDERR, "\n[" . static::engine()->value . "] $line\n");
    }
}
