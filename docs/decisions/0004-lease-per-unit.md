# 4. A lease on each unit, not a lock on the batch

*2026-12-22*

The first design had five pieces: a claim, a state machine, a lock with expiry, a watchdog and a chain of timeouts. Compared under real faults with [a recipe made only with Laravel](../../experiments/native-recipe/README.md), it did not write a better record, and it repeated calls when the queue delivered the job of a live worker again.

## Decision

Two states, `pending` and `completed`, and a date in each unit until which it belongs to one run. That date is written and compared with the clock of the database.

- **To claim:** `FOR UPDATE SKIP LOCKED` in a short transaction that writes a token and the date. The rows are not locked during your work.
- **To close:** the update only matches if the token is still the one of this run. What counts is the token, not the date: closing late is valid if nobody else took the unit.
- **To recover:** nothing. When the date passes, the unit can be claimed.

The units claimed most often go last and in smaller chunks, so that one that kills its worker ends up alone.

## Rejected

- **A lock of the engine**, `GET_LOCK()` or an advisory lock. It recovers sooner after a crash, but it disappears without notice when the connection drops while the worker is alive.
- **A lock in the cache.** Its expiry depends on the clock of each machine.
- **[`symfony/lock`](https://packagist.org/packages/symfony/lock).** It does the lock well, with the clock of the database. But a lock on the batch does not stop one bad unit from holding back the rest, and with a lease on each unit it is not needed.
- **Keeping the rows locked while you work.** It forces a transaction to stay open during an HTTP call of several seconds.
- **A watchdog.** One more process that can die, to do what the date already does.

## Consequences

Two runs can work on the same partition at once, with different units. Who needs only one puts a lock around it. And a dead worker is noticed when its lease expires, not before.
