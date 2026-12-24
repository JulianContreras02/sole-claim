<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Guarantees\App;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use SoleClaim\SoleClaim;
use SoleClaim\Tests\Guarantees\Support\Sabotage;
use SoleClaim\Unit;
use SoleClaim\Workload;

/**
 * Calls an external system for each unit and saves the result inside complete(). The environment of each worker says where
 * it stops or dies, so the tests do not depend on hitting the right moment.
 */
final class Deliver implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    private static ?\PDO $receiver = null;

    public function __construct()
    {
        $this->timeout = self::setting('JOB_TIMEOUT', 60);
    }

    public static function workload(): Workload
    {
        return new Workload('deliveries', self::setting('CHUNK', 5), worstChunkSeconds: 1, leaseSeconds: self::setting('LEASE', 3));
    }

    public function handle(SoleClaim $soleClaim): void
    {
        if (getenv('SABOTAGE') === Sabotage::SESSION_LOCK && ! self::lockOfTheSession()) {
            return;
        }
        $soleClaim->run(self::workload(), 'p', budgetSeconds: 2, work: static function (array $units): void {
            foreach ($units as $unit) {
                self::call($unit);
                (void) $unit->complete('delivered', static function () use ($unit): void {
                    DB::table('effects')->insert(['unit_key' => $unit->key, 'pid' => getmypid()]);
                    self::stopIf('write', $unit);
                    usleep(self::setting('WRITE_MS', 0) * 1000);
                    if (self::chosen('commit', $unit)) {
                        touch(getenv('SITE') . '/cut'); // the proxy loses the answer of the next commit
                    }
                });
            }
        });
    }

    /** The external system: it remembers what it received, whatever happens later in the database of the application. */
    private static function call(Unit $unit): void
    {
        self::$receiver ??= new \PDO((string) getenv('RECEIVER_DSN'), options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        self::$receiver->prepare('INSERT INTO calls (unit_key, pid, php_time) VALUES (?, ?, ?)')->execute([$unit->key, getmypid(), time()]);
        self::stopIf('call', $unit);
        if (self::chosen('poison', $unit)) {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    private static function chosen(string $moment, Unit $unit): bool
    {
        return getenv('STOP_AT') === $moment && getenv('STOP_UNIT') === $unit->key;
    }

    /** Waits until the test says so, or for ever. */
    private static function stopIf(string $moment, Unit $unit): void
    {
        if (! self::chosen($moment, $unit)) {
            return;
        }
        $site = (string) getenv('SITE');
        $session = DB::scalar(DB::getDriverName() === 'mysql' ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()');
        \assert(is_scalar($session));
        file_put_contents("$site/stopped.new", (string) $session);
        rename("$site/stopped.new", "$site/stopped");
        while (! is_file("$site/go")) {
            usleep(20_000);
            clearstatcache();
        }
    }

    private static function lockOfTheSession(): bool
    {
        return (bool) DB::scalar(DB::getDriverName() === 'mysql' ? "SELECT GET_LOCK('deliveries', 0)" : 'SELECT pg_try_advisory_lock(1)::int');
    }

    private static function setting(string $name, int $default): int
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? (int) $value : $default;
    }
}
