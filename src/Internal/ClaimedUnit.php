<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

/** @internal A row that this run has just claimed. */
final readonly class ClaimedUnit
{
    /**
     * @param int<1, max> $timesClaimed including this one
     * @param bool        $reclaimed    its previous run never reported back
     */
    public function __construct(
        public int $id,
        public string $key,
        public int $timesClaimed,
        public bool $reclaimed,
    ) {}
}
