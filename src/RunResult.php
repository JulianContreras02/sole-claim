<?php

declare(strict_types=1);

namespace SoleClaim;

/** What happened to every unit a run claimed: claimed = completed + failed + released + lost. */
final readonly class RunResult
{
    /**
     * @internal
     *
     * @param int<0, max> $claimed   units handed to this run, counting again those it claimed twice
     * @param int<0, max> $completed closed by this run, and committed
     * @param int<0, max> $failed    recorded as failed; they can be claimed again
     * @param int<0, max> $released  given back without blame; they can be claimed again
     * @param int<0, max> $lost      another run claimed them because their lease expired. More than 0 means chunks take longer
     *                               than leaseSeconds: external calls are being repeated
     */
    public function __construct(
        public int $claimed,
        public int $completed,
        public int $failed,
        public int $released,
        public int $lost,
    ) {
        if ($claimed !== $completed + $failed + $released + $lost) {
            throw new \LogicException("Unaccounted units: $claimed claimed, but $completed completed, $failed failed, $released released and $lost lost.");
        }
    }
}
