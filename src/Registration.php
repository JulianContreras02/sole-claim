<?php

declare(strict_types=1);

namespace SoleClaim;

/** What a register() call did. */
final readonly class Registration
{
    /**
     * @internal
     *
     * @param int<0, max>      $registered  units that did not exist before and now do
     * @param list<InvalidRow> $invalid     up to 100 rows of the source that were left out. With a $limit, an iterable only
     *                                      reports the ones it got to read
     * @param bool             $moreInvalid whether there are more than those
     */
    public function __construct(
        public int $registered,
        public array $invalid,
        public bool $moreInvalid,
    ) {}
}
