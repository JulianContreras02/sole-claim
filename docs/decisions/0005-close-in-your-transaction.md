# 5. Closing inside the transaction of your writes

*2026-12-24*

If the outcome is saved first and your write later, or the other way round, a worker can die in between.

## Decision

`complete()` receives a closure with your writes. It opens a transaction, marks the unit if it is still of this run, runs the closure and commits. Without the unit, the closure does not run. If you already had a transaction open, it uses that one and lets you commit.

It returns `false` when the unit was lost, and PHP warns if you ignore that answer.

It promises nothing about calls to other systems: those cannot be inside a transaction. For them there is a key per unit, the same in every attempt.

## Rejected

- **A separate method for each step**, such as `begin()` and `finish()`. Forgetting one, or an exception between them, leaves the work half done.
- **Repeating your writes after a deadlock.** The closure may have done something that is not in the database. The error reaches you and the unit comes back.
- **A key per chunk.** A chunk is not the same in the next attempt, so its key would change.
- **An exception when the unit is lost.** It is not an error: another run has it. It would also stop the units that are still yours.

## Consequences

Your writes have to use the same connection as the library. In Laravel that is checked by [the tests of the bridge](../../tests/Laravel/Contract/ApplicationContract.php) and chosen in one setting.
