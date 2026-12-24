<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Guarantees\Support;

use Illuminate\Support\Facades\DB;
use SoleClaim\Internal\Connection;
use SoleClaim\Internal\Platform;
use SoleClaim\Internal\SqlConnection;
use SoleClaim\Laravel\Internal\IlluminateSession;
use SoleClaim\SoleClaim;

/**
 * The library without one of its guards. Each guarantee is tested twice, and the second time, without the guard, the same
 * test must see it broken: one that would pass anyway proves nothing.
 */
final readonly class Sabotage implements Connection
{
    /** A claim ignores the lease of the others. */
    public const string NO_LEASE = 'no-lease';

    /** A close does not ask whose the unit is. */
    public const string NO_TOKEN = 'no-token';

    /** The lease is written and compared with the clock of PHP. */
    public const string PHP_CLOCK = 'php-clock';

    /** A lease never expires. */
    public const string NO_EXPIRY = 'no-expiry';

    /** Nobody counts how many times a unit was claimed. */
    public const string NO_COUNT = 'no-count';

    /** What the user writes is committed on its own, just before the close. */
    public const string SEPARATE_WRITE = 'separate-write';

    /** A close that fails is done again, without asking whether it had been committed. */
    public const string REPEATED_CLOSE = 'repeated-close';

    /** A lock of the session protects the job in place of the lease: {@see \SoleClaim\Tests\Guarantees\App\Deliver} takes it. */
    public const string SESSION_LOCK = 'session-lock';

    public function __construct(private Connection $inner, private string $guard) {}

    /** What the package binds in an application, but without the guard. */
    public static function inLaravel(string $guard): SoleClaim
    {
        $session = new IlluminateSession(static fn(): \Illuminate\Database\Connection => DB::connection(), static fn(): mixed => app('db.transactions'));

        return new SoleClaim(new self(new SqlConnection($session), $guard));
    }

    public function platform(): Platform
    {
        return $this->inner->platform();
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($this->without($sql), $params);
    }

    public function select(string $sql, array $params = []): array
    {
        return $this->inner->select($this->without($sql), $params);
    }

    public function close(\Closure $guard, ?\Closure $write): bool
    {
        if ($this->guard === self::SEPARATE_WRITE) {
            if ($write !== null) {
                $write();
            }

            return $this->inner->close($guard, null);
        }
        try {
            return $this->inner->close($guard, $write);
        } catch (\PDOException $e) {
            return $this->guard === self::REPEATED_CLOSE ? $this->inner->close(static fn(): bool => true, $write) : throw $e;
        }
    }

    public function ownTransaction(string $operation, \Closure $work): mixed
    {
        return $this->inner->ownTransaction($operation, $work);
    }

    public function abandonOpenTransaction(): bool
    {
        return $this->inner->abandonOpenTransaction();
    }

    private function without(string $sql): string
    {
        return match ($this->guard) {
            self::NO_LEASE, self::SESSION_LOCK => $this->replace($sql, 'SKIP LOCKED', '/ AND \(leased_until IS NULL OR leased_until < \w+\(\d?\)\)/', ''),
            self::NO_EXPIRY => $this->replace($sql, 'SKIP LOCKED', '/ OR leased_until < \w+\(\d?\)/', ''),
            self::NO_COUNT => $this->replace($sql, 'SET run_token = ?', '/times_claimed = LEAST\(times_claimed, 2147483646\) \+ 1, /', ''),
            self::NO_TOKEN => $this->replace($sql, "SET state = 'completed'", "/AND state = 'pending' AND run_token = \\?/", 'AND (run_token = ? OR 1 = 1)'),
            self::PHP_CLOCK => (string) preg_replace('/\b(UTC_TIMESTAMP\(6\)|statement_timestamp\(\))/', $this->phpNow(), $sql),
            self::SEPARATE_WRITE, self::REPEATED_CLOSE => $sql,
            default => throw new \LogicException("Unknown guard: {$this->guard}"),
        };
    }

    private function phpNow(): string
    {
        return match ($this->platform()) {
            Platform::MySql => gmdate("'Y-m-d H:i:s'"),
            Platform::PostgreSql => gmdate("'Y-m-d H:i:s+00'") . '::timestamptz',
        };
    }

    /** Fails if the statement changed and the guard is no longer where it was: the control would control nothing. */
    private function replace(string $sql, string $mark, string $guard, string $with): string
    {
        if (! str_contains($sql, $mark)) {
            return $sql;
        }
        $result = (string) preg_replace($guard, $with, $sql, count: $count);

        return $count > 0 ? $result : throw new \LogicException("There is no such guard in: $sql");
    }
}
