<?php

declare(strict_types=1);

namespace SoleClaim;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SoleClaim\Internal\Connection;
use SoleClaim\Internal\Dialect;
use SoleClaim\Internal\PdoSession;
use SoleClaim\Internal\Reporter;
use SoleClaim\Internal\Runner;
use SoleClaim\Internal\SqlConnection;
use SoleClaim\Internal\SqlReader;
use SoleClaim\Internal\SqlRegistrar;
use SoleClaim\Internal\SqlUnitStore;

/**
 * Entry point: register units of work, claim and process them, and read their status.
 *
 * Every write goes through the connection it was built with, always on the primary.
 */
final class SoleClaim
{
    private readonly Dialect $dialect;

    private bool $charsetChecked = false;

    /** @internal Use {@see self::usingPdo()}, or let the Laravel container inject it. */
    public function __construct(
        private readonly Connection $connection,
        string $table = 'work_units',
        private readonly ?LoggerInterface $logger = null,
        private readonly ?EventDispatcherInterface $events = null,
    ) {
        if (preg_match('/\A[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)?\z/', $table) !== 1) {
            throw InvalidUsage::badText("The table name \"$table\"", 'must be made of letters, digits and "_", with an optional schema before a dot');
        }
        $this->dialect = new Dialect($connection->platform(), $table);
    }

    /**
     * Not for a connection managed by Laravel: DB::transaction() and DB::afterCommit() would not see the transaction.
     * Inject SoleClaim there instead.
     *
     * @param \PDO $pdo the SAME connection your code writes with, in ERRMODE_EXCEPTION; MySQL or PostgreSQL
     *
     * @throws InvalidUsage unsupported driver or error mode, or an invalid table name
     */
    public static function usingPdo(
        \PDO $pdo,
        string $table = 'work_units',
        ?LoggerInterface $logger = null,
        ?EventDispatcherInterface $events = null,
    ): self {
        return new self(new SqlConnection(new PdoSession($pdo)), $table, $logger, $events);
    }

    /**
     * Records every unit of the source that is not in the control table yet. Safe to repeat and to run in parallel:
     * a unit is registered once, for good, and registering it again changes nothing.
     *
     * Works in rounds, each in its own transaction, until the source has nothing new. Invalid rows never stop the
     * valid ones: they come back in the result.
     *
     * @param int<1, max>|null $limit most units to register in this call; null registers everything pending. Use this and
     *                                never a LIMIT inside the source query, which would offer the same rows forever
     *
     * @throws InvalidUsage inside an open transaction, or when the source query lacks a required column
     *
     * @phpstan-impure
     */
    #[\NoDiscard('it lists the rows that could NOT be registered: check $result->invalid')]
    public function register(Workload $workload, Source $source, ?int $limit = null): Registration
    {
        self::checkPositive('limit', $limit ?? 1);
        $this->checkCharset();

        return new SqlRegistrar($this->connection, $this->dialect)->register($workload->name, $source, $limit);
    }

    /**
     * Claims chunks of one partition and hands them to $work, one after another, until there is nothing left to claim or
     * the budget is spent. While its lease lasts, a claimed unit belongs to this run only. A unit that
     * fails is not claimed again by the same run. The run also ends if $work gives units back unresolved, after a fail()
     * or after losing one.
     *
     * $work must resolve every unit it receives with complete(), completeWithoutWriting() or fail(). If it throws, the
     * failure is recorded and the SAME exception is rethrown, so your queue applies its own retries.
     *
     * @param int<1, max>                          $budgetSeconds no new chunk starts after this; the last one may still
     *                                                            take worstChunkSeconds more
     * @param callable(non-empty-list<Unit>): mixed $work
     *
     * @throws UnsafeTimings the process would be killed before budgetSeconds + worstChunkSeconds; nothing was claimed
     * @throws InvalidUsage  inside an open transaction (nothing was claimed), or $work left units or a transaction open
     * @throws \Throwable    whatever $work throws, untouched
     *
     * @phpstan-impure
     */
    public function run(Workload $workload, string $partition, int $budgetSeconds, callable $work): RunResult
    {
        self::checkPositive('budgetSeconds', $budgetSeconds);
        $this->checkCharset();

        return new Runner(
            $this->connection,
            new SqlUnitStore($this->connection, $this->dialect),
            new Reporter($this->logger, $this->events, $workload->name, $partition),
        )->run($workload, $partition, $budgetSeconds, $work);
    }

    /**
     * Partitions with units that can be claimed right now, in no particular order: whom to serve first is your decision.
     *
     * A failed unit is offered again at once, so "while (claimable())" may never end.
     *
     * @return list<ClaimablePartition>
     *
     * @phpstan-impure
     */
    public function claimable(Workload $workload): array
    {
        $this->checkCharset();

        return new SqlReader($this->connection, $this->dialect)->claimable($workload->name);
    }

    /**
     * Counts per partition, for dashboards. Reads every unit of the workload: do not poll it in a tight loop.
     *
     * @return list<PartitionStatus>
     *
     * @phpstan-impure
     */
    public function status(Workload $workload): array
    {
        $this->checkCharset();

        return new SqlReader($this->connection, $this->dialect)->status($workload->name);
    }

    /**
     * PHP does not enforce the int<1, max> of the documentation.
     *
     * @throws InvalidUsage
     */
    private static function checkPositive(string $what, int $given): void
    {
        if ($given < 1) {
            throw InvalidUsage::outOfRange($what, $given, 1, null);
        }
    }

    /**
     * Through another encoding, two different keys may come back from the server as the same "??". Not checked when built,
     * because in Laravel the connection is resolved later.
     *
     * @throws InvalidUsage
     */
    private function checkCharset(): void
    {
        if ($this->charsetChecked) {
            return;
        }
        $used = $this->connection->select($this->dialect->mysql
            ? "SELECT CONCAT_WS(',', @@character_set_client, @@character_set_connection, @@character_set_results) AS charset"
            : "SELECT current_setting('client_encoding') AS charset")[0]['charset'];
        if ($used !== ($this->dialect->mysql ? 'utf8mb4,utf8mb4,utf8mb4' : 'UTF8')) {
            throw InvalidUsage::notUtf8(is_string($used) ? $used : 'unknown');
        }
        $this->charsetChecked = true;
    }
}
