<?php

declare(strict_types=1);

namespace SoleClaim;

/** A row of the source that cannot be a unit. It is offered again every time until you fix it or filter it out. */
final readonly class InvalidRow
{
    /**
     * @internal
     *
     * @param string|null $unitKey      as the source gave it; may not be valid UTF-8
     * @param string|null $partitionKey as the source gave it; may not be valid UTF-8
     * @param string      $reason       for people, for example "unit_key is longer than 255 characters"
     */
    public function __construct(
        public ?string $unitKey,
        public ?string $partitionKey,
        public string $reason,
    ) {}
}
