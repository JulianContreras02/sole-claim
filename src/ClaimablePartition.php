<?php

declare(strict_types=1);

namespace SoleClaim;

/** A partition with work to do. */
final readonly class ClaimablePartition
{
    /**
     * @internal
     *
     * @param string      $partition what run() expects
     * @param int<1, max> $units     how many units can be claimed right now
     */
    public function __construct(
        public string $partition,
        public int $units,
    ) {}
}
