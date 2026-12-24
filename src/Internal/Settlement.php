<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

/** @internal Where each unit of a chunk ended, by id. Every unit is in exactly one of the first four lists. */
final readonly class Settlement
{
    /**
     * @param list<int>                                      $completed
     * @param list<int>                                      $failed
     * @param list<int>                                      $released
     * @param list<int>                                      $lost
     * @param list<array{string, non-empty-list<int>}> $startedFailing those of $failed that had never failed, by reason
     */
    public function __construct(
        public array $completed,
        public array $failed,
        public array $released,
        public array $lost,
        public array $startedFailing,
    ) {}
}
