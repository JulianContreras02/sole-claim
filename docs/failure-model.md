# Failure model

What the library assumes, what it covers and what it does not. The [table of the README](../README.md#what-it-guarantees) links each guarantee to its test.

## What it needs

1. The table, your writes and the source of `Source::query()` are in the same database, through the primary server.
2. The database keeps what it confirmed, and its clock does not jump.
3. Something sends work regularly: cron or the scheduler of Laravel.
4. `worstChunkSeconds` is true. That means a timeout on every HTTP and SQL call: a process that is blocked in one can outlive the timeout of its queue.
5. All the processes use the same `Workload`: the same name and the same timings.

## Two rules about time

- `worstChunkSeconds` + 1 < `leaseSeconds`. If it is not so, `Workload` cannot be created.
- `budgetSeconds` + `worstChunkSeconds` < the time left to the process. If it is not so and the process has an alarm, as the workers of Laravel do, `run()` refuses to start.

`leaseSeconds` is also how long the units of a dead worker take to come back. Raising it "to be safe" is paid there.

## What it does not cover

| Fault | What happens |
|---|---|
| The worker dies, freezes for longer than the lease, or loses the answer of the external system | The call is repeated. The record is still correct |
| The external system does not honour the idempotency key | The effect is repeated. The library cannot avoid it |
| A replica without the last commits becomes the primary | Closed units may come back as pending, and their work is repeated |
| The clock of the database jumps forward | Every lease expires at once: repeated calls and many warnings |
| The clock of the database jumps back | The units of a dead run take that much longer to come back |
| A unit that always fails | It is tried in each run, without end. It does not hold back the healthy ones |
| A chunk that never fits in its lease | If other runs keep taking its units, it may never finish |
| New units keep arriving, at least one full chunk each time | The ones that were claimed most often may wait without limit |
| Two runs at once in one partition | They work with different units. The external system receives calls from both |
| Order | Units are claimed roughly by age. Nothing promises it |
| Rows edited by hand | Nothing is promised |
| A closed row is deleted | The unit can be registered and worked on again, if the source still offers it |
| Different timings or names in different processes | Each one checks its own. Another name is another workload, with all its units again |
| On MySQL, a listener of `TransactionCommitting` that hides a deadlock | `complete()` can say `true` with nothing saved. On PostgreSQL it is detected |
| Calls from `DB::afterCommit()` | They follow the rules of Laravel: they are lost if the process dies after the commit |
| A migration over a table with that name | It fails. It neither adapts nor replaces it |

`timesClaimed` counts how many times a unit was claimed, not how many it failed: a deployment that restarts the workers raises it too. A unit is *abandoned* when its lease expired and nobody closed it, and its worker may still be alive.

## What nobody has tested

- The queues of Redis and SQS, Horizon and Octane. The tests with real workers use the `database` queue.
- PgBouncer or other poolers, and reading from replicas.
- Managed databases, such as RDS or Aurora.
- `schema:dump` in Laravel.
- Windows. The library needs nothing from Linux, but its tests do.
