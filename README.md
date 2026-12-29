# Sole Claim

[![CI](https://github.com/JulianContreras02/sole-claim/actions/workflows/ci.yml/badge.svg)](https://github.com/JulianContreras02/sole-claim/actions/workflows/ci.yml) · [Español](README.es.md)

Batch work for PHP where every unit is registered once and settled once, even when a worker dies halfway. MySQL and PostgreSQL. With Laravel or without it.

> **Not released yet.** `composer require` will work from the first version on.

You have rows that need slow work, usually a call to another system: send an invoice, reconcile a payment, export a file. The library keeps one table that says which rows are done and who has the others, and lends them to your job a few at a time.

**What it promises.** No unit of work is registered twice or gets two outcomes, even if the worker is SIGKILLed, the queue delivers the job twice, or the external API is down. What you write inside `complete()`, on the same connection, is committed with that outcome or not at all.

**The small print.** A unit can be claimed again when its attempt fails or its lease expires, so the work itself may run more than once: external side effects are at-least-once. Every unit carries a stable idempotency key; repeated calls are harmless only if the receiving system honours it.

## What it guarantees

Each row was tested on MySQL and PostgreSQL. The *control* is the same test with that protection removed: it has to go wrong, or the test proves nothing.

| When this happens | You still get this | Test | Control |
|---|---|---|---|
| A worker is killed with `SIGKILL`, or by the timeout of the queue | Its units come back when their lease expires, and each one gets one outcome | [killed](tests/Guarantees/WorkersContract.php#L51 "testAfterASigkillTheRedeliveredJobClosesEverything"), [timeout](tests/Guarantees/WorkersContract.php#L81 "testAfterATimeoutOfTheQueueTheRedeliveredJobClosesEverything"), [six workers, killed at random](tests/Guarantees/WorkersContract.php#L367 "testSixWorkersThatKeepBeingKilledCloseEverythingOnce") | [no expiry](tests/Guarantees/WorkersContract.php#L59 "testControlWithoutTheExpiryOfTheLeaseTheUnitsOfADeadWorkerNeverComeBack"), [writes outside](tests/Guarantees/WorkersContract.php#L377 "testControlTheSameKillsDuplicateResultsWrittenOutsideTheClose") |
| It is killed between your write and the commit | Neither your write nor the outcome is stored | [half written](tests/Guarantees/WorkersContract.php#L98 "testASigkillBetweenTheWriteAndTheCommitLeavesNoHalfResult") | [write outside](tests/Guarantees/WorkersContract.php#L105 "testControlAWriteOutsideTheTransactionOfTheCloseIsRepeated") |
| The same job is delivered twice, or many run at once | While its lease is valid, a unit belongs to one run only | [delivered twice](tests/Guarantees/WorkersContract.php#L126 "testADoubleDeliveryRepeatsNoCall"), [race of 8 processes](tests/Guarantees/RaceContract.php#L24 "testEveryUnitIsRegisteredOnceAndHandedToOneRunOnly") | [no lease](tests/Guarantees/WorkersContract.php#L134 "testControlWithoutTheLeaseADoubleDeliveryRepeatsCalls"), [race without lease](tests/Guarantees/RaceContract.php#L39 "testWithoutTheLeaseThisSameRaceHandsUnitsTwice") |
| A slow worker wakes up after losing its units | `complete()` returns `false` and nothing of it is written | [slow worker](tests/Guarantees/WorkersContract.php#L159 "testASlowWorkerThatLostItsUnitsWritesNothing"), [both at once](tests/Contract/UnitStoreContract.php#L227 "testACloseThatCrossesATakeoverLoses") | [no token](tests/Guarantees/WorkersContract.php#L167 "testControlWithoutTheTokenBothWorkersWriteTheirResult") |
| The clock of a worker is five hours ahead or behind | Nothing changes: only the clock of the database counts | [ahead](tests/Guarantees/WorkersContract.php#L190 "testAWorkerFiveHoursAheadRepeatsNoCallOfALiveOne"), [ahead and killed](tests/Guarantees/WorkersContract.php#L219 "testTheUnitsOfAWorkerThatDiesFiveHoursAheadComeBackOnTime"), [behind](tests/Guarantees/WorkersContract.php#L246 "testNobodyTakesTheUnitsOfALiveProcessFiveHoursBehind") | [clock of PHP](tests/Guarantees/WorkersContract.php#L198 "testControlWithTheClockOfPhpAWorkerFiveHoursAheadRepeatsCalls"), [and killed](tests/Guarantees/WorkersContract.php#L226 "testControlWithTheClockOfPhpTheUnitsOfAWorkerThatDiesFiveHoursAheadDoNotComeBack"), [behind](tests/Guarantees/WorkersContract.php#L254 "testControlWithTheClockOfPhpTheUnitsOfAProcessFiveHoursBehindAreTaken") |
| The database connection drops during your call | The units are still yours | [connection cut](tests/Guarantees/WorkersContract.php#L276 "testAWorkerThatLosesItsConnectionDuringACallKeepsItsUnits") | [lock of the session](tests/Guarantees/WorkersContract.php#L285 "testControlALockOfTheSessionIsLostWithTheConnection") |
| It drops while committing, and the answer is lost | The outcome is neither repeated nor forgotten | [lost answer](tests/Guarantees/WorkersContract.php#L310 "testACommitWhoseAnswerIsLostIsNeitherRepeatedNorForgotten") | [repeating the close](tests/Guarantees/WorkersContract.php#L318 "testControlRepeatingTheCloseWhenTheAnswerIsLostDuplicatesTheResult") |
| The same rows are offered again, or by two processes | They are registered once | [again](tests/Contract/RegisterContract.php#L20 "testAUnitIsRegisteredOnceForGood"), [two processes](tests/Contract/RegisterContract.php#L287 "testAUnitThatAnotherProcessRegistersMeanwhileIsNotCounted"), [race](tests/Guarantees/RaceContract.php#L24 "testEveryUnitIsRegisteredOnceAndHandedToOneRunOnly") | |
| A unit always fails, or kills its worker every time | The others finish: the bad one ends up alone in its chunk | [kills its worker](tests/Guarantees/WorkersContract.php#L340 "testAUnitThatKillsItsWorkerEndsUpAlone"), [always fails](tests/Contract/RunContract.php#L334 "testUnitsThatAlwaysFailDoNotStarveTheHealthyOnes") | [no count](tests/Guarantees/WorkersContract.php#L348 "testControlWithoutTheCountOfClaimsAUnitThatKillsItsWorkerBlocksTheRest") |
| Your code hides a database error inside `complete()` | It is never reported as saved | [hidden error](tests/Contract/ConnectionContract.php#L239 "testWritesThatSwallowADeadlockAreNeverReportedAsSaved") | |
| The process would be killed before a chunk can end | The run refuses to start and says why | [alarm](tests/Contract/RunContract.php#L488 "testItRefusesToStartIfTheProcessWouldBeKilledHalfway") | |

These tests look for a violation and have found none. That is evidence, not a proof.

## What it does not guarantee

| | What can happen | What to do |
|---|---|---|
| **External effects** | A call is repeated if the worker dies, freezes for longer than the lease, or loses the answer | Send `$unit->idempotencyKey` to a system that honours it |
| **Attempts without end** | A unit that always fails is tried again in every run. There is no maximum | Close it with an outcome of your own, or listen to `UnitsStartedFailing` |
| **Slow work** | A chunk that takes longer than its lease can lose its units again and again | Smaller chunks, a longer lease, and a timeout on every call |
| **Recovery on its own** | The library starts nothing. If nobody sends another job, nothing comes back | A scheduled task, as in the example below |
| **Order, or one run at a time** | Two runs can work on the same partition, with different units | If you need one, take a lock around the run |
| **True timings** | It checks the numbers that you declare, not the ones that happen. It warns afterwards | Add up the timeouts of all your calls |
| **What the database loses** | A replica promoted without the last commits brings closed units back | Synchronous replication, and the idempotency key |
| **A clock that jumps in the database** | Forward, all the leases expire at once. Backward, they last longer | Keep that server synchronised without jumps |
| **Rows changed by hand** | Deleting a closed unit registers it again if your query still offers it | Filter the source by date before deleting |
| **Several databases** | The table, your writes and the source of `Source::query()` share one connection | For another source, `Source::iterable()` |

The [failure model](docs/failure-model.md) has the full list, and what nobody has tested yet: Redis, SQS, Horizon, Octane and PgBouncer.

## When not to use it

**You do not need a library to avoid duplicates.** We built the same job with nothing but Laravel and put it through the same faults: it [never wrote a wrong record](experiments/native-recipe/README.md). What you get here is that guarantee already built, with a test for each guard, and usable outside Laravel.

| If this is your case | Better |
|---|---|
| One Laravel application, synchronised clocks, and somebody who will look after that code | [The recipe](experiments/native-recipe/README.md#the-recipe) |
| The work only touches your database and takes milliseconds | One transaction with `FOR UPDATE SKIP LOCKED` |
| What must survive is the job, not the row | [`kpconnell/laravel-jobwarden`](https://packagist.org/packages/kpconnell/laravel-jobwarden) |
| A process with several steps, waits or compensations | [Temporal](https://docs.temporal.io/) or [`durable-workflow/workflow`](https://packagist.org/packages/durable-workflow/workflow) |
| Going through a table one single time | [`kstmostofa/laravel-backfill`](https://packagist.org/packages/kstmostofa/laravel-backfill) |

It also loses in two places that we measured: after a `SIGKILL`, a lock of the database engine recovers sooner (4.9 s against 7.2 s), and after five seconds with the API down the recipe finishes first (10.2 s against 11.7 s). [Every alternative, one by one](docs/alternatives.md).

## Laravel

Needs PHP 8.5, Laravel 13, and MySQL 8.4+ or PostgreSQL 15+. The SQLite database of a new Laravel application is not supported, not even for the tests.

```bash
composer require sole-claim/sole-claim
php artisan vendor:publish --tag=sole-claim-migrations
```

As an example, this welcomes every new user by email. It notes the date in a column of the application:

```php
<?php // database/migrations/2026_01_02_000000_add_welcomed_at_to_users.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('welcomed_at')->nullable());
    }
};
```

```bash
php artisan migrate
```

The job is an ordinary one. It receives a few units at a time, does the slow part, and closes each one together with its own writes:

```php
<?php // app/Jobs/WelcomeUsers.php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use SoleClaim\SoleClaim;
use SoleClaim\Workload;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

class WelcomeUsers implements ShouldQueue
{
    use Queueable;

    // More than budgetSeconds + worstChunkSeconds, and less than retry_after in config/queue.php.
    public int $timeout = 80;

    public static function workload(): Workload
    {
        // Your estimate of what ten emails take at worst: set a "timeout" for the mailer in config/mail.php, it has none.
        // If the worker dies, its units come back 120 s after it claimed them.
        return new Workload('welcome', chunkSize: 10, worstChunkSeconds: 40, leaseSeconds: 120);
    }

    public function handle(SoleClaim $soleClaim): void
    {
        $soleClaim->run(self::workload(), 'all', budgetSeconds: 30, work: function (array $units): void {
            foreach ($units as $unit) {
                $user = User::find($unit->key);

                if ($user === null) {
                    (void) $unit->completeWithoutWriting('deleted'); // an exception here would come back every minute

                    continue;
                }

                try {
                    Mail::raw("Welcome, $user->name!", function (Message $message) use ($user, $unit): void {
                        $message->to($user->email)->subject('Welcome');
                        $message->getHeaders()->addTextHeader('Idempotency-Key', $unit->idempotencyKey);
                    });
                } catch (TransportExceptionInterface $e) {
                    $unit->fail($e); // it will be claimed again

                    continue;
                } catch (RfcComplianceException) {
                    (void) $unit->completeWithoutWriting('invalid address'); // trying again would not help

                    continue;
                }

                $closed = $unit->complete('sent', function () use ($user): void {
                    $user->forceFill(['welcomed_at' => now()])->save();
                });

                if (! $closed) {
                    Log::notice('Another worker has this user now: the email may arrive twice.', ['user' => $user->id]);
                }
            }
        });
    }
}
```

Closing a unit returns `false` if another worker has it now, and PHP asks you to look at that answer: ignoring it raises a warning, which Laravel turns into an exception. When it changes nothing for you, write `(void)`.

A scheduled task registers what is new and sends a job if there is something to claim. It is also what recovers the work of a dead worker:

```php
<?php // routes/console.php

use App\Jobs\WelcomeUsers;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use SoleClaim\SoleClaim;
use SoleClaim\Source;

Schedule::call(function (SoleClaim $soleClaim): void {
    $registration = $soleClaim->register(WelcomeUsers::workload(), Source::query(
        "SELECT id AS unit_key, 'all' AS partition_key, id AS sort_key FROM users WHERE created_at > ?",
        [now()->subDays(3)->toDateTimeString()],
    ));

    if ($registration->invalid !== []) {
        Log::warning('Some users cannot be registered.', ['rows' => $registration->invalid]);
    }

    foreach ($soleClaim->claimable(WelcomeUsers::workload()) as $partition) {
        WelcomeUsers::dispatch();
    }
})->everyMinute()->name('welcome-users');
```

Then run the scheduler and the workers. This example has a single partition, `'all'`, so it sends one job per minute; with several, such as one per country, more workers go faster:

```bash
php artisan schedule:work
php artisan queue:work
```

### Testing your job

A new application runs its tests on SQLite. In `phpunit.xml`, set `DB_CONNECTION` and `DB_DATABASE` to a MySQL or PostgreSQL database that is only for tests: `RefreshDatabase` empties it. The transaction it opens around each test does not count as one of yours.

```php
<?php // tests/Feature/WelcomeUsersTest.php

namespace Tests\Feature;

use App\Jobs\WelcomeUsers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use Tests\TestCase;

class WelcomeUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_welcomes_a_new_user(): void
    {
        $user = User::factory()->create();
        $registration = $this->app->make(SoleClaim::class)
            ->register(WelcomeUsers::workload(), Source::iterable([$user->id => 'all']));
        $this->assertSame(1, $registration->registered);

        WelcomeUsers::dispatchSync();

        $this->assertNotNull($user->refresh()->welcomed_at);
        $this->assertDatabaseHas('work_units', ['unit_key' => (string) $user->id, 'outcome' => 'sent']);
    }
}
```

### Settings

Publish them only to change them: `php artisan vendor:publish --tag=sole-claim-config`.

| Setting | Default | |
|---|---|---|
| `connection` | the default one | Must be the connection your jobs write with |
| `table` | `work_units` | Set it before running the migration. At most 47 characters, with the prefix of the connection |

## Without Laravel

Create the table with [`resources/schema/mysql.sql`](resources/schema/mysql.sql) or [`pgsql.sql`](resources/schema/pgsql.sql) and call `SoleClaim::usingPdo($pdo)`. [This example](examples/plain-php.php) issues one invoice per paid order, from cron.

The core does not install or load anything from Laravel.

## Versions

| | Tested in every push |
|---|---|
| PHP | 8.5, 8.6 |
| Laravel, optional | 13 |
| MySQL | 8.4, 9.7 |
| PostgreSQL | 15, 16, 17, 18, 19 |

Only versions with active support, and for MySQL only the long-term ones. [Why, and what happens when one leaves](docs/decisions/0006-supported-versions.md). MariaDB and SQLite are not supported.

## More

- [Why it is built like this](docs/decisions/README.md): nine decisions, and what was rejected in each one.
- [The failure model](docs/failure-model.md) and [the alternatives](docs/alternatives.md).
- [How to run the tests](CONTRIBUTING.md), [what changed](CHANGELOG.md) and [how to report a vulnerability](SECURITY.md).

[MIT licence](LICENSE).
