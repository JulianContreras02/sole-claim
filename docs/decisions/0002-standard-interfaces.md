# 2. Two standard interfaces and no more

*2026-12-22*

A library without a framework is expected to talk through the PHP-FIG interfaces. Some of them would do harm here.

## Decision

PSR-3 for the log and PSR-14 for the events. Both are optional: nothing depends on somebody listening, and a listener that throws cannot break a run.

There is no standard for the database, which is the heart of the library. See [the next decision](0003-database-port.md).

## Rejected

- **PSR-20, the clock.** It looks right and is the opposite of what is needed. A lease is written by one machine and compared by another, so it only means something with a clock that both share: the one of the database. Accepting a clock from outside would invite the failure that [the tests with a wrong clock](../../tests/Guarantees/WorkersContract.php) look for.
- **PSR-6 and PSR-16, the cache.** Keeping leases there brings back a second store that can disagree with the table.
- **PSR-11, the container.** There is one object to build, and it receives everything in its constructor.

## Consequences

To test a lease that expires you cannot move a fake clock. The tests of this repository change the date in the table instead.
