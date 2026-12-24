<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;
use SoleClaim\RunResult;
use SoleClaim\Unit;
use SoleClaim\UnsafeTimings;
use SoleClaim\Workload;

/** @internal The cycle of one run: claim a chunk, hand it out, settle it, and again. */
final readonly class Runner
{
    /** Their ids travel in every claim, so that they are not claimed twice by the same run. */
    private const int MAX_FAILED = 10_000;

    public function __construct(private Connection $db, private SqlUnitStore $store, private Reporter $reporter) {}

    /**
     * @param callable(non-empty-list<Unit>): mixed $work
     *
     * @throws UnsafeTimings
     * @throws InvalidUsage
     * @throws \Throwable
     */
    public function run(Workload $workload, string $partition, int $budgetSeconds, callable $work): RunResult
    {
        self::checkTimeout($workload, $budgetSeconds);
        $tally = new Tally();
        try {
            $this->cycle($workload, $partition, $budgetSeconds, $work, $tally);
        } catch (\Throwable $e) {
            if ($tally->counts()['claimed'] > 0) {
                $this->reporter->interrupted($tally);
            }

            throw $e;
        }

        return $tally->result();
    }

    /**
     * @param callable(non-empty-list<Unit>): mixed $work
     *
     * @throws \Throwable
     */
    private function cycle(Workload $workload, string $partition, int $budgetSeconds, callable $work, Tally $tally): void
    {
        $runToken = bin2hex(random_bytes(16));
        $size = max(1, $workload->chunkSize);
        $floor = 1;
        $failed = [];
        $start = hrtime(true);
        do {
            $chunkStart = hrtime(true);
            $claimed = $this->store->claim($workload->name, $partition, $runToken, $workload->leaseSeconds, $size, $floor, $failed);
            if ($claimed === []) {
                return;
            }
            $tally->claimed(count($claimed));
            $this->reporter->reclaimed(array_column(array_filter($claimed, static fn(ClaimedUnit $unit): bool => $unit->reclaimed), 'key'));

            $chunk = Chunk::of($workload->name, $runToken, $claimed, $this->store);
            $error = $chunk->hand($work);
            $settlement = $this->settle($chunk, $runToken, $error, $tally);
            $seconds = self::secondsSince($chunkStart);
            if ($seconds > $workload->worstChunkSeconds) {
                $this->reporter->slow($seconds, $workload->worstChunkSeconds);
            }
            if ($error !== null) {
                throw $error;
            }

            $failed = [...$failed, ...$settlement->failed];
            if ($settlement->completed !== []) {
                $floor = min($size, 2 * count($claimed)); // it works: the next chunk may be larger
            }
        } while ($settlement->released === [] && count($failed) < self::MAX_FAILED && self::secondsSince($start) < $budgetSeconds);
    }

    /**
     * Whatever happens here, the error of the work is what the caller must see.
     *
     * @throws \Throwable
     */
    private function settle(Chunk $chunk, string $runToken, ?\Throwable $error, Tally $tally): Settlement
    {
        try {
            $transactionLeftOpen = $this->db->abandonOpenTransaction();
            $settlement = $this->store->settle($chunk->ids(), $runToken, $chunk->reasons($error, $transactionLeftOpen));
            $tally->settled($settlement);
            foreach ($settlement->startedFailing as [$reason, $ids]) {
                $this->reporter->startedFailing($chunk->keys($ids), $reason);
            }
            $this->reporter->lost($chunk->keys($settlement->lost));
            $this->reporter->released($chunk->keys($settlement->released));
            $this->reporter->failedAfterCompleted($chunk->keys($chunk->markedAsFailed($settlement->completed)));
        } catch (\Throwable $e) {
            if ($error === null) {
                throw $e;
            }
            $this->reporter->notSettled($e);

            throw $error;
        }
        if ($error === null && ($mistake = $chunk->mistake($settlement, $transactionLeftOpen)) !== null) {
            throw $mistake;
        }

        return $settlement;
    }

    /**
     * The alarm is the real limit, whoever set it: a property of the job, an option of the worker or a plain pcntl_alarm().
     * Without the extension, or without an alarm, nothing is going to kill the process.
     *
     * @throws UnsafeTimings
     */
    private static function checkTimeout(Workload $workload, int $budgetSeconds): void
    {
        if (! function_exists('pcntl_alarm')) {
            return;
        }
        $left = pcntl_alarm(0); // the only way to read it is to cancel it
        if ($left === 0) {
            return;
        }
        pcntl_alarm($left);
        if ($budgetSeconds + $workload->worstChunkSeconds >= $left) {
            throw UnsafeTimings::timeoutTooShort($workload->name, $budgetSeconds, $workload->worstChunkSeconds, $left);
        }
    }

    private static function secondsSince(int $nanoseconds): float
    {
        return (hrtime(true) - $nanoseconds) / 1e9;
    }
}
