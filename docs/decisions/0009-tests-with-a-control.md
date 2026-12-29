# 9. Real engines, real workers and a control for each test

*2026-12-28*

A test of concurrency that passes says little: perhaps nothing happened at the same time.

## Decision

- Every test of SQL runs on the real engines. There is no fake database.
- [The faults are real](../../tests/Guarantees/WorkersContract.php): processes of `queue:work` that receive `SIGKILL`, freeze, lose their connection or run with a wrong clock.
- Each protection has a control: the same test without it. If the control does not fail, the build does.
- The tests are also tested. A tool breaks the code on purpose, SQL included, and counts what nobody notices. At least 90 % has to be noticed, and 100 % in the SQL of the core.
- Nothing is repeated until it passes.

## Rejected

- **SQLite in memory.** It is fast and has neither `SKIP LOCKED` nor the errors that matter.
- **Mocks of the connection.** They check that the code says what it says.
- **Coverage as the goal.** It measures which lines ran, not whether anybody would notice that they are wrong.

## Consequences

The suite needs Docker and takes minutes. The tests of mutation are the slowest, so they run once a week, and by hand when needed. And what the tests say is that no violation was found, never that there cannot be one.
