<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\RunResult;

/** @internal The count of a run, chunk by chunk. */
final class Tally
{
    /** @var array{claimed: int<0, max>, completed: int<0, max>, failed: int<0, max>, released: int<0, max>, lost: int<0, max>} */
    private array $counts = ['claimed' => 0, 'completed' => 0, 'failed' => 0, 'released' => 0, 'lost' => 0];

    /** @param int<1, max> $units */
    public function claimed(int $units): void
    {
        $this->counts['claimed'] += $units;
    }

    public function settled(Settlement $settlement): void
    {
        $this->counts['completed'] += count($settlement->completed);
        $this->counts['failed'] += count($settlement->failed);
        $this->counts['released'] += count($settlement->released);
        $this->counts['lost'] += count($settlement->lost);
    }

    /** @return array{claimed: int<0, max>, completed: int<0, max>, failed: int<0, max>, released: int<0, max>, lost: int<0, max>} */
    public function counts(): array
    {
        return $this->counts;
    }

    public function result(): RunResult
    {
        return new RunResult(...$this->counts);
    }
}
