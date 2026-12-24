<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\ClaimablePartition;
use SoleClaim\PartitionStatus;

/** @internal The two reads. Every age and every deadline is compared by the clock of the database. */
final readonly class SqlReader
{
    public function __construct(private Connection $db, private Dialect $dialect) {}

    /** @return list<ClaimablePartition> */
    public function claimable(string $workload): array
    {
        return array_map(
            static fn(array $row): ClaimablePartition => new ClaimablePartition(Column::text($row['partition_key']), max(1, Column::int($row['units']))),
            $this->db->select($this->dialect->sql(
                "SELECT partition_key, COUNT(*) AS units FROM {table}
                WHERE workload = ? AND state = 'pending' AND (leased_until IS NULL OR leased_until < {now}) GROUP BY partition_key",
            ), [$workload]),
        );
    }

    /** @return list<PartitionStatus> */
    public function status(string $workload): array
    {
        // Grouped by state first, which is the order of the index in MySQL: by partition alone, it reads the table row by
        // row. Each count comes from one state only, so MAX just picks it.
        $rows = $this->db->select($this->dialect->sql(
            "SELECT partition_key, MAX(completed) AS completed, MAX(in_flight) AS in_flight, MAX(abandoned) AS abandoned, MAX(failed) AS failed,
                MAX(waiting) AS waiting, MAX(abandoned_for) AS abandoned_for
            FROM (SELECT partition_key,
                COUNT(CASE WHEN state = 'completed' THEN 1 END) AS completed,
                COUNT(CASE WHEN state = 'pending' AND leased_until >= {now} THEN 1 END) AS in_flight,
                COUNT(CASE WHEN state = 'pending' AND leased_until < {now} THEN 1 END) AS abandoned,
                COUNT(CASE WHEN state = 'pending' AND leased_until IS NULL AND first_failed_at IS NOT NULL THEN 1 END) AS failed,
                COUNT(CASE WHEN state = 'pending' AND leased_until IS NULL AND first_failed_at IS NULL THEN 1 END) AS waiting,
                {abandoned_for} AS abandoned_for
                FROM {table} WHERE workload = ? GROUP BY state, partition_key) s
            GROUP BY partition_key",
            ['{abandoned_for}' => $this->dialect->secondsSince("MIN(CASE WHEN state = 'pending' AND leased_until < {now} THEN leased_until END)")],
        ), [$workload]);

        return array_map(static fn(array $row): PartitionStatus => new PartitionStatus(
            Column::text($row['partition_key']),
            self::count($row['completed']),
            self::count($row['in_flight']),
            self::count($row['abandoned']),
            self::count($row['failed']),
            self::count($row['waiting']),
            $row['abandoned_for'] === null ? null : self::count($row['abandoned_for']),
        ), $rows);
    }

    /** @return int<0, max> */
    private static function count(mixed $value): int
    {
        return max(0, Column::int($value));
    }
}
