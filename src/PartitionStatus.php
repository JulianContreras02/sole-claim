<?php

declare(strict_types=1);

namespace SoleClaim;

/** Every unit of a partition, counted once: the total is completed + inFlight + abandoned + failed + waiting. */
final readonly class PartitionStatus
{
    /**
     * @internal
     *
     * @param int<0, max>      $completed           closed with an outcome
     * @param int<0, max>      $inFlight            claimed, with a valid lease
     * @param int<0, max>      $abandoned           claimed, with an expired lease. The run died, or is just slower than its lease
     * @param int<0, max>      $failed              not claimed now, and failed at least once
     * @param int<0, max>      $waiting             not claimed now, and never failed
     * @param int<0, max>|null $abandonedForSeconds since the oldest expired lease, by the clock of the database; null if none
     */
    public function __construct(
        public string $partition,
        public int $completed,
        public int $inFlight,
        public int $abandoned,
        public int $failed,
        public int $waiting,
        public ?int $abandonedForSeconds,
    ) {}
}
