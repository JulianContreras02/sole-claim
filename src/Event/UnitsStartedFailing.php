<?php

declare(strict_types=1);

namespace SoleClaim\Event;

/**
 * Units that failed for the FIRST time, all with the same error. Later failures of the same units are not announced again.
 *
 * Dispatched after the commit. A process killed in between loses it: for a full picture, read SoleClaim::status().
 */
final readonly class UnitsStartedFailing
{
    /**
     * @param non-empty-list<string> $unitKeys
     */
    public function __construct(
        public string $workload,
        public string $partition,
        public array $unitKeys,
        public string $error,
    ) {}
}
