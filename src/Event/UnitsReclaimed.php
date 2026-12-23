<?php

declare(strict_types=1);

namespace SoleClaim\Event;

/**
 * Units claimed again because their previous run never reported back: it died, or it is slower than its lease. Their
 * external calls may be about to repeat.
 *
 * Dispatched after the commit of the claim and before the work starts, so it also tells of units that kill the worker. The time of
 * your listeners is spent from the lease: queue them.
 */
final readonly class UnitsReclaimed
{
    /**
     * @param non-empty-list<string> $unitKeys
     */
    public function __construct(
        public string $workload,
        public string $partition,
        public array $unitKeys,
    ) {}
}
