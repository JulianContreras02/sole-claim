<?php

declare(strict_types=1);

namespace SoleClaim;

use SoleClaim\Internal\Text;
use SoleClaim\Internal\UnitStore;

/**
 * A unit claimed by this run. Resolve it once, before your callable returns: complete(), completeWithoutWriting() or fail().
 */
final class Unit
{
    /** Same value in every attempt, safe for an HTTP header. Send it so the other side can discard repeated calls. */
    public readonly string $idempotencyKey;

    private \Throwable|string|null $failure = null;

    private ?\Throwable $threw = null;

    private bool $lost = false;

    private bool $retired = false;

    /**
     * @internal
     *
     * @param string      $key          the unit_key of your source
     * @param int<1, max> $timesClaimed including this one. It is NOT a failure count: deploys, dead workers and outages of the
     *                                  other side raise it too, so do not give a unit up for this number alone
     */
    public function __construct(
        string $workload,
        public readonly string $key,
        public readonly int $timesClaimed,
        private readonly int $id,
        private readonly string $runToken,
        private readonly UnitStore $store,
    ) {
        // Part of the compatibility promise: another formula would make the receiver accept old calls again.
        $this->idempotencyKey = hash('sha256', $workload . "\0" . $key);
    }

    /**
     * Closes the unit AND runs $write in one transaction of your connection: both are committed, or neither.
     *
     * Opens the transaction, or joins yours if there is one. The unit is closed first; $write only runs if that worked. If
     * $write throws, everything is rolled back, the unit stays open and the exception reaches you. $write is never retried.
     *
     * If $write catches a database error, it must rethrow it: the engine may have rolled the transaction back already.
     *
     * On PostgreSQL, inside a REPEATABLE READ or SERIALIZABLE transaction of yours, losing the unit may surface as a
     * serialization failure (40001) instead of false: run your whole transaction again.
     *
     * After a false inside a transaction of yours, end it soon: on MySQL it may keep the row locked, and the run that owns
     * the unit now waits for it.
     *
     * If a listener or a DB::afterCommit() callback of your application throws once it is committed, that exception reaches
     * you too, with the unit closed and everything saved.
     *
     * Do not write before or after this call what must exist only once, and do not call other systems inside $write.
     *
     * @param string            $outcome 1 to 64 characters of your own vocabulary: "synced", "rejected"…
     * @param \Closure(): mixed $write   uses the same connection and leaves its transaction open; the return value is ignored
     *
     * @return bool false if another run claimed the unit after its lease expired: nothing was written
     *
     * @throws InvalidUsage this run already completed or failed the unit, or the transaction ended before the commit
     * @throws \Throwable   whatever $write throws, untouched
     *
     * @phpstan-impure
     */
    #[\NoDiscard('false means another run owns this unit now and nothing was written')]
    public function complete(string $outcome, \Closure $write): bool
    {
        return $this->close($outcome, $write);
    }

    /**
     * Closes a unit that leaves nothing in your database. If you do write something for it, use complete().
     *
     * @return bool false if another run claimed the unit after its lease expired: nothing was written
     *
     * @throws InvalidUsage this run already completed or failed the unit
     *
     * @phpstan-impure
     */
    #[\NoDiscard('false means another run owns this unit now and nothing was written')]
    public function completeWithoutWriting(string $outcome): bool
    {
        return $this->close($outcome, null);
    }

    /**
     * Blames this unit, and only this one. It can be claimed again as soon as the chunk ends.
     *
     * Then go on with the other units, or stop with "return" or "throw $reason": the ones you did not resolve are released
     * without being marked as failed. Stop only when the other side is down: stopping at a unit that always fails delays
     * the healthy ones.
     *
     * Recorded when the chunk ends, so a rollback of yours does not undo it.
     *
     * @param \Throwable|string $reason stored with the unit, cut to 2,000 characters, and sent in the alert: keep secrets
     *                                  out of it
     *
     * @throws InvalidUsage after the chunk ended
     */
    public function fail(\Throwable|string $reason): void
    {
        $this->checkInUse();
        $this->failure = $reason;
    }

    /** @internal */
    public function failure(): \Throwable|string|null
    {
        return $this->failure;
    }

    /** @internal what left the last complete() that threw */
    public function threw(): ?\Throwable
    {
        return $this->threw;
    }

    /** @internal whether a close found that another run has the unit */
    public function wasLost(): bool
    {
        return $this->lost;
    }

    /** @internal its chunk ended */
    public function retire(): void
    {
        $this->retired = true;
    }

    private function close(string $outcome, ?\Closure $write): bool
    {
        $this->checkInUse();
        try {
            $closed = $this->tryToClose($outcome, $write);
        } catch (\Throwable $e) {
            $this->threw = $e;

            throw $e;
        }
        $this->lost = ! $closed;

        return $closed;
    }

    private function tryToClose(string $outcome, ?\Closure $write): bool
    {
        if (($problem = Text::problem($outcome, 64)) !== null) {
            throw InvalidUsage::badText('The outcome', $problem);
        }
        if ($this->failure !== null) {
            throw InvalidUsage::completedAfterFail($this->key);
        }

        return $this->store->complete($this->id, $this->runToken, $outcome, $write);
    }

    /** @throws InvalidUsage */
    private function checkInUse(): void
    {
        if ($this->retired) {
            throw InvalidUsage::usedAfterItsChunk($this->key);
        }
    }
}
