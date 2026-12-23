<?php

declare(strict_types=1);

namespace SoleClaim;

use SoleClaim\Internal\Text;

/**
 * A named kind of work and its timings. Declare it in ONE place and use that same object to register and to run.
 *
 * The name is part of every idempotency key and of the identity of every unit: renaming a workload registers all its
 * units again. If two environments share the same third-party account, put the environment in the name.
 */
final readonly class Workload
{
    /** Covers what worstChunkSeconds cannot see: rounding, and the gap between the claim and the first line of your code. */
    private const int MARGIN_SECONDS = 1;

    private const int MAX_CHUNK_SIZE = 1000;

    /**
     * @param string $name              1 to 64 characters, unique per kind of work
     * @param int    $chunkSize         most units handed to your code at once
     * @param int    $worstChunkSeconds how long a FULL chunk can take, from the claim to the last commit: add up the
     *                                  timeouts of all its HTTP and SQL calls. Declared, not enforced: a chunk that takes
     *                                  longer is logged as a warning
     * @param int    $leaseSeconds      how long a claimed unit is yours. Also how long the units of a dead run take to come
     *                                  back, so do not inflate it
     *
     * @throws UnsafeTimings worstChunkSeconds + 1 must be less than leaseSeconds
     * @throws InvalidUsage
     */
    public function __construct(
        public string $name,
        public int $chunkSize,
        public int $worstChunkSeconds,
        public int $leaseSeconds,
    ) {
        if (($problem = Text::problem($name, 64)) !== null) {
            throw InvalidUsage::badText('The workload name', $problem);
        }
        if ($chunkSize < 1 || $chunkSize > self::MAX_CHUNK_SIZE) {
            throw InvalidUsage::outOfRange('chunkSize', $chunkSize, 1, self::MAX_CHUNK_SIZE);
        }
        if ($worstChunkSeconds < 1) {
            throw InvalidUsage::outOfRange('worstChunkSeconds', $worstChunkSeconds, 1, null);
        }
        if ($worstChunkSeconds + self::MARGIN_SECONDS >= $leaseSeconds) {
            throw UnsafeTimings::leaseTooShort($name, $worstChunkSeconds, $leaseSeconds, self::MARGIN_SECONDS);
        }
    }
}
