<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SoleClaim\Event\UnitsReclaimed;
use SoleClaim\Event\UnitsStartedFailing;

/** @internal What a run tells the outside, always about data that is already committed. */
final readonly class Reporter
{
    public function __construct(
        private ?LoggerInterface $logger,
        private ?EventDispatcherInterface $events,
        private string $workload,
        private string $partition,
    ) {}

    /** @param list<string> $keys */
    public function reclaimed(array $keys): void
    {
        if ($keys !== []) {
            $this->dispatch(new UnitsReclaimed($this->workload, $this->partition, $keys));
        }
    }

    /** @param non-empty-list<string> $keys */
    public function startedFailing(array $keys, string $error): void
    {
        $this->dispatch(new UnitsStartedFailing($this->workload, $this->partition, $keys, $error));
    }

    /** @param list<string> $keys */
    public function lost(array $keys): void
    {
        $this->units('Units were lost: their lease expired and another run claimed them. External calls are being repeated; raise leaseSeconds or lower chunkSize.', $keys);
    }

    /** @param list<string> $keys */
    public function released(array $keys): void
    {
        $this->units('Units were released without being resolved. They can be claimed again.', $keys);
    }

    /** @param list<string> $keys */
    public function failedAfterCompleted(array $keys): void
    {
        $this->units('fail() was called on units already completed by this run. They stay completed.', $keys);
    }

    public function slow(float $seconds, int $worstChunkSeconds): void
    {
        $this->log('A chunk took longer than worstChunkSeconds. Declare the real worst case: the lease is checked against it.', ['seconds' => $seconds, 'worstChunkSeconds' => $worstChunkSeconds]);
    }

    /** The exception itself reaches the caller. */
    public function interrupted(Tally $tally): void
    {
        $this->log('A run ended by an exception.', $tally->counts());
    }

    /** Its units come back when their lease expires. */
    public function notSettled(\Throwable $e): void
    {
        $this->log('A chunk could not be settled after its work threw. Its open units come back when their lease expires.', ['exception' => $e]);
    }

    /** A broken listener must not leave units without settling. */
    private function dispatch(object $event): void
    {
        try {
            $this->events?->dispatch($event);
        } catch (\Throwable $e) {
            $this->log('A listener of ' . $event::class . ' threw. The run goes on.', ['exception' => $e]);
        }
    }

    /** @param list<string> $keys */
    private function units(string $message, array $keys): void
    {
        if ($keys !== []) {
            $this->log($message, ['units' => $keys]);
        }
    }

    /** @param array<string, mixed> $context */
    private function log(string $message, array $context): void
    {
        try {
            $this->logger?->warning($message, ['workload' => $this->workload, 'partition' => $this->partition] + $context);
        } catch (\Throwable) {
            // There is nowhere left to tell it, and it must not replace the result of the run or the error of the work.
        }
    }
}
