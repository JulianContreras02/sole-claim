<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;
use SoleClaim\Unit;

/** @internal The units handed out together, and who is to blame for what happened to them. Knows nothing of the database. */
final readonly class Chunk
{
    private const string FORGOTTEN = 'The work returned without resolving this unit.';

    private const string TRANSACTION_LEFT_OPEN = 'The work returned with a transaction still open.';

    /** @param non-empty-array<int, Unit> $units by id */
    private function __construct(private array $units) {}

    /** @param non-empty-list<ClaimedUnit> $claimed */
    public static function of(string $workload, string $runToken, array $claimed, UnitStore $store): self
    {
        $units = [];
        foreach ($claimed as $unit) {
            $units[$unit->id] = new Unit($workload, $unit->key, $unit->timesClaimed, $unit->id, $runToken, $store);
        }

        return new self($units);
    }

    /**
     * @param callable(non-empty-list<Unit>): mixed $work
     *
     * @return \Throwable|null what the work threw
     */
    public function hand(callable $work): ?\Throwable
    {
        try {
            $work(array_values($this->units));

            return null;
        } catch (\Throwable $e) {
            return $e;
        } finally {
            foreach ($this->units as $unit) {
                $unit->retire();
            }
        }
    }

    /** @return non-empty-list<int> */
    public function ids(): array
    {
        return array_keys($this->units);
    }

    /**
     * Why each unit fails, if it turns out to be open. The ones without a reason are released.
     *
     * @return array<int, string> by id
     */
    public function reasons(?\Throwable $error, bool $transactionLeftOpen): array
    {
        $reasons = [];
        $attributed = false;
        foreach ($this->units as $id => $unit) {
            $failure = $unit->failure();
            if ($failure !== null) {
                $reasons[$id] = is_string($failure) ? $failure : self::describe($failure);
            } elseif ($unit->threw() !== null && self::carries($error, $unit->threw())) {
                $reasons[$id] = self::describe($unit->threw());
                $attributed = true;
            }
            $attributed = $attributed || ($failure instanceof \Throwable && self::carries($error, $failure));
        }

        // The rest. They fail too when nobody took the blame for the stop, and are released when somebody did.
        $common = match (true) {
            $error !== null => $attributed ? null : self::describe($error),
            $transactionLeftOpen => self::TRANSACTION_LEFT_OPEN,
            $this->stoppedOnPurpose() => null,
            default => self::FORGOTTEN,
        };

        return $common === null ? $reasons : $reasons + array_fill_keys($this->ids(), $common);
    }

    /** The mistake of a work that returned normally. */
    public function mistake(Settlement $settlement, bool $transactionLeftOpen): ?InvalidUsage
    {
        if ($transactionLeftOpen) {
            return InvalidUsage::transactionLeftOpen();
        }
        $forgotten = $this->stoppedOnPurpose() ? [] : $this->keys($settlement->failed);

        return $forgotten === [] ? null : InvalidUsage::unitsLeftOpen($forgotten, count($this->units));
    }

    /**
     * @param list<int> $ids
     *
     * @return ($ids is non-empty-list ? non-empty-list<string> : list<string>)
     */
    public function keys(array $ids): array
    {
        return array_map(fn(int $id): string => $this->units[$id]->key, $ids);
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int> those marked with fail()
     */
    public function markedAsFailed(array $ids): array
    {
        return array_values(array_filter($ids, fn(int $id): bool => $this->units[$id]->failure() !== null));
    }

    /** After a fail(), or after learning that another run took a unit, it is fine to return and leave the rest. */
    private function stoppedOnPurpose(): bool
    {
        return array_any($this->units, static fn(Unit $unit): bool => $unit->failure() !== null || $unit->wasLost());
    }

    private static function carries(?\Throwable $error, \Throwable $cause): bool
    {
        for (; $error !== null; $error = $error->getPrevious()) {
            if ($error === $cause) {
                return true;
            }
        }

        return false;
    }

    private static function describe(\Throwable $e): string
    {
        return $e->getMessage() !== '' ? $e->getMessage() : $e::class;
    }
}
