<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Contract;

use SoleClaim\Internal\PdoConnection;
use SoleClaim\Registration;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Support\RecordingConnection;
use SoleClaim\Tests\Support\StoreTestCase;
use SoleClaim\Unit;

/** The indexes of the shipped DDL serve the statements the library really sends, on a table where most of the work is done. */
abstract class QueryPlanContract extends StoreTestCase
{
    private const int UNITS = 20_000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("TRUNCATE TABLE {$this->table}"); // a table swollen by other tests would change the plans
        $digits = '(' . implode(' UNION ALL ', array_map(static fn(int $d): string => "SELECT $d AS d", range(0, 9))) . ')';
        $n = '(a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d)';
        $now = static::onMySql() ? 'UTC_TIMESTAMP(6)' : 'now()';
        $this->db->exec("INSERT INTO {$this->table} (workload, unit_key, partition_key, state, times_claimed, registered_at, last_transition_at)
            SELECT 'w', CONCAT('u', $n), CONCAT('p', MOD($n, 100)), CASE WHEN $n < 18000 THEN 'completed' ELSE 'pending' END, 1, $now, $now
            FROM $digits a, $digits b, $digits c, $digits e, $digits f WHERE $n < " . self::UNITS);
        $this->rows((static::onMySql() ? 'ANALYZE TABLE ' : 'VACUUM ANALYZE ') . $this->table);
    }

    public function testClaimReadsTheQueueIndexInOrder(): void
    {
        $plan = $this->planOf('FOR UPDATE SKIP LOCKED', function (SoleClaim $soleClaim): void {
            $soleClaim->run($this->work, 'p7', 1, static function (array $units): void {
                array_walk($units, static fn(Unit $unit) => $unit->fail('stop'));
            });
        });

        self::assertStringContainsString('_queue_index', $plan);
        self::assertDoesNotMatchRegularExpression('/sort|Seq Scan|Table scan/i', $plan);
    }

    public function testClaimableReadsOnlyTheIndexAndOnlyTheOpenUnits(): void
    {
        $plan = $this->planOf('COUNT(*) AS units', fn(SoleClaim $soleClaim): array => $soleClaim->claimable($this->work));

        self::assertMatchesRegularExpression(static::onMySql() ? '/Covering index \S+ .*_queue_index/' : '/_queue_index/', $plan);
        self::assertDoesNotMatchRegularExpression('/Seq Scan|Table scan on \S*work_units/i', $plan);
        self::assertLessThan(self::UNITS / 5, self::rowsRead($plan), $plan);
    }

    public function testStatusReadsEachUnitOnceAndInMySqlOnlyTheIndex(): void
    {
        $plan = $this->planOf('in_flight', fn(SoleClaim $soleClaim): array => $soleClaim->status($this->work));

        if (static::onMySql()) {
            self::assertMatchesRegularExpression('/Covering index \S+ .*_queue_index/', $plan);
        }
        self::assertLessThanOrEqual(self::UNITS, self::rowsRead($plan), $plan);
    }

    public function testRegisteringProbesTheUniqueIndex(): void
    {
        $plan = $this->planOf('ORDER BY s.sort_key', fn(SoleClaim $soleClaim): Registration => $soleClaim->register($this->work, Source::iterable(['u1' => 'p', 'new' => 'p'])));

        self::assertStringContainsString('_identity_unique', $plan);
        self::assertDoesNotMatchRegularExpression('/Seq Scan|Table scan on u\b/i', $plan);
    }

    public function testCountingWhatWasReallyInsertedProbesTheUniqueIndex(): void
    {
        if (! static::onMySql()) {
            $this->expectNotToPerformAssertions(); // PostgreSQL says it in the INSERT

            return;
        }
        $plan = $this->planOf('COUNT(*) AS n', fn(SoleClaim $soleClaim): Registration => $soleClaim->register($this->work, Source::iterable(['new 1' => 'p', 'new 2' => 'p'])));

        self::assertMatchesRegularExpression('/Index range scan on \S+ using \S+_identity_unique/', $plan);
        self::assertLessThanOrEqual(2, self::rowsRead($plan), $plan);
    }

    /** @param \Closure(SoleClaim): mixed $operation */
    private function planOf(string $mark, \Closure $operation): string
    {
        $connection = new RecordingConnection(new PdoConnection($this->db));
        $operation(new SoleClaim($connection, $this->table));
        foreach ($connection->selects as [$sql, $params]) {
            if (str_contains($sql, $mark)) {
                $rows = $this->rows((static::onMySql() ? 'EXPLAIN ANALYZE ' : 'EXPLAIN (ANALYZE, COSTS OFF, TIMING OFF, SUMMARY OFF) ') . $sql, $params);

                return implode("\n", array_map(static fn(array $row): string => is_string($line = current($row)) ? $line : '', $rows));
            }
        }
        self::fail("No statement with \"$mark\" was sent.");
    }

    /** The largest number of rows that any step of the plan really produced. */
    private static function rowsRead(string $plan): int
    {
        preg_match_all('/actual[^)]*?rows=([\d.e+]+)/', $plan, $found);

        return $found[1] === [] ? throw new \LogicException("No row counts in:\n$plan") : (int) max(array_map(floatval(...), $found[1]));
    }
}
