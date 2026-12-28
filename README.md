# Sole Claim

Batch work for PHP where every unit is registered once and settled once, even when a worker dies halfway. MySQL and PostgreSQL. With Laravel or without it.

> **Not released yet.** This page only covers what is needed to try it.

**What it promises.** No unit of work is registered twice or gets two outcomes, even if the worker is SIGKILLed, the queue delivers the job twice, or the external API is down. What you write inside `complete()`, on the same connection, is committed with that outcome or not at all.

**What it does not.** A unit can be claimed again when its attempt fails or its lease expires, so the work itself may run more than once: external side effects are at-least-once. Every unit carries a stable idempotency key; repeated calls are harmless only if the receiving system honours it.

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

Create the table with `resources/schema/mysql.sql` or `pgsql.sql` and call `SoleClaim::usingPdo($pdo)`. See `examples/plain-php.php` and `examples/invoicing.php` in the repository.
