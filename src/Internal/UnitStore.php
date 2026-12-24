<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/** @internal The operations on the control table. */
interface UnitStore
{
    /**
     * @param \Closure(): mixed|null $write runs only if the close affected its row
     *
     * @return bool false = the row no longer belongs to this token
     *
     * @throws InvalidUsage
     * @throws \Throwable whatever $write throws
     *
     * @phpstan-impure
     */
    public function complete(int $id, string $runToken, string $outcome, ?\Closure $write): bool;
}
