<?php

declare(strict_types=1);

namespace SoleClaim;

/** The declared times cannot work. Change the numbers, not the code. Nothing was claimed. */
final class UnsafeTimings extends \LogicException implements SoleClaimException
{
    /** @internal */
    public static function leaseTooShort(string $workload, int $worstChunk, int $lease, int $margin): self
    {
        $needed = $worstChunk + $margin + 1;

        return new self("Workload \"$workload\": leaseSeconds ($lease) must be greater than worstChunkSeconds ($worstChunk) + $margin s of margin. "
            . 'Otherwise another run claims the units while this one is still working, the external calls repeat and the units may never complete. '
            . "Raise leaseSeconds to $needed or more, or lower chunkSize or the timeouts of your calls and declare a smaller worstChunkSeconds.");
    }

    /** @internal */
    public static function timeoutTooShort(string $workload, int $budget, int $worstChunk, int $secondsLeft): self
    {
        $needed = $budget + $worstChunk + 1;

        return new self("Workload \"$workload\": budgetSeconds ($budget) + worstChunkSeconds ($worstChunk) must be less than the $secondsLeft s left before the process timeout. "
            . 'Otherwise the worker is killed in the middle of a chunk and its units wait for their lease to expire. '
            . "Leave the job $needed s or more (its \$timeout or the --timeout of the worker), or lower budgetSeconds.");
    }
}
