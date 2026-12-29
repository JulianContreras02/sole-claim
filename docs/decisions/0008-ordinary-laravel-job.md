# 8. In Laravel, an ordinary job

*2026-12-24*

## Decision

`SoleClaim` is injected in `handle()` of a job like any other. The timeout, the attempts and the queue are still the ones of Laravel, and `RefreshDatabase` works in your tests without any option.

Migrations are published, not run on their own. Laravel only has to know the connection and the name of the table: the timings live in the code, next to the work that they measure.

## Rejected

- **A base class.** It takes the only place for inheritance, and hides in the parent what the job needs to say: its timeout.
- **A middleware of the job.** It would decide about the whole job, and the unit of account here is the row.
- **Listening to `JobFailed` to free the units.** A process that receives `SIGKILL` does not announce anything. The lease has to be enough on its own, so the listener would only add a second path.
- **A facade.** Injection already works everywhere where it would be used.

## Consequences

Something has to send jobs regularly. A job that is delivered again before the lease expires finds nothing to do and ends well: it is the scheduled task that brings the work back.

Laravel turns warnings into exceptions, so ignoring the answer of `complete()` stops the job.
