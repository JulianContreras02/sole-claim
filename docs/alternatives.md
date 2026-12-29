# Why not simply…?

Read in the code and the documentation of each project on 2026-12-22, with the versions of that day. *Executed* means that it went through [our own faults](../experiments/native-recipe/README.md); the rest was only read.

## With Laravel alone

| | What it solves | What it leaves to you |
|---|---|---|
| [`Cache::lock()`](https://github.com/laravel/framework/blob/v13.48.0/src/Illuminate/Cache/DatabaseLock.php), executed | One owner at a time, with expiry | The expiry uses the clock of each machine |
| [`WithoutOverlapping`](https://laravel.com/docs/13.x/queues), executed | Two jobs do not start at once | Without `expireAfter()` a killed worker blocks it for 24 hours. It does not stop a late write |
| [`ShouldBeUnique`](https://github.com/laravel/framework/blob/v13.48.0/src/Illuminate/Bus/UniqueLock.php) | One copy in the queue | Which rows are done. `ShouldBeUniqueUntilProcessing` lets go before the work starts |
| [`Bus::batch()`](https://github.com/laravel/framework/blob/v13.48.0/src/Illuminate/Bus/Batch.php) | Counting and reacting to a group of jobs | Which rows are new, and which were left halfway |
| [`withoutOverlapping()`](https://laravel.com/docs/13.x/scheduling) of the scheduler | One tick at a time | After killing it, 24 hours by default |
| [`tries`, `backoff` and `retry_after`](https://laravel.com/docs/13.x/queues) | A lost job comes back | Which units were halfway. In SQS the time is [another setting](https://docs.aws.amazon.com/AWSSimpleQueueService/latest/SQSDeveloperGuide/sqs-visibility-timeout.html) |
| [`ThrottlesExceptions` and `RateLimited`](https://laravel.com/docs/13.x/queues) | Calling less when an API is down. The library does not do it: use them together | |
| [Horizon](https://packagist.org/packages/laravel/horizon) | Supervising and scaling | The guarantee is the same as without it |

All those pieces, well put together, are [the recipe](../experiments/native-recipe/README.md#the-recipe). It is correct, and it breaks if one guard is missing.

## With the database

| | What it solves | What it leaves to you |
|---|---|---|
| `FOR UPDATE SKIP LOCKED` | Each row for one process, without clocks. For quick work it is the best answer | [The lock lasts as long as the transaction](https://www.postgresql.org/docs/18/explicit-locking.html): it stays open during your HTTP call |
| [`GET_LOCK()`](https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html) and [advisory locks](https://www.postgresql.org/docs/18/explicit-locking.html), executed | They recover first after a crash | They are lost with the connection. [PgBouncer](https://www.pgbouncer.org/features.html) does not support the session ones in transaction mode |

## With another package

| | What it solves | What it leaves to you |
|---|---|---|
| [`symfony/lock`](https://packagist.org/packages/symfony/lock) 8.2, executed | The lock, complete and with the clock of the database | Everything that is not the lock: which rows are new, the late write, the bad unit |
| [`symfony/messenger`](https://packagist.org/packages/symfony/messenger) 8.2 | Delivering again, and not handling a message twice | Its unit is the message, not the row |
| [`malkusch/lock`](https://packagist.org/packages/malkusch/lock) 3.1 | Locks of the engine | They have no expiry. It did not accept PHP 8.6 |
| [`symfony/workflow`](https://packagist.org/packages/symfony/workflow), [`spatie/laravel-model-states`](https://packagist.org/packages/spatie/laravel-model-states) | Which changes of state are valid | They check in memory and save later: two processes can pass |
| [`kpconnell/laravel-jobwarden`](https://packagist.org/packages/kpconnell/laravel-jobwarden) 1.19, the closest one | Jobs that survive, with the clock of the database and tests with `SIGKILL` | Its unit is the job. It replaces the queue, and needs Laravel |
| [`kstmostofa/laravel-backfill`](https://packagist.org/packages/kstmostofa/laravel-backfill) 1.2 | Going through a table once, with a cursor | It is not for work that keeps arriving |
| [Temporal](https://docs.temporal.io/encyclopedia/retry-policies), [`durable-workflow/workflow`](https://packagist.org/packages/durable-workflow/workflow) | Processes of several steps that last days | Another way of programming, and Temporal needs a server. [Their activities are repeated too](https://durable-workflow.com/docs/constraints/activity-constraints) |

If something here is no longer true, please [say so](../CONTRIBUTING.md).
