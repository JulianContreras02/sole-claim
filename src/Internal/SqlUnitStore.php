<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidUsage;

/**
 * @internal The three moments of a unit: claimed by a run, closed by its work, and settled with the rest of its chunk.
 *
 * A unit belongs to the run whose token is in its row. Every write after the claim demands that token, so a run that
 * lost the unit changes nothing, however late it arrives.
 */
final readonly class SqlUnitStore implements UnitStore
{
    private const int MAX_REASON = 2_000;

    public function __construct(private Connection $db, private Dialect $dialect) {}

    /**
     * @param int       $floor    units that may travel together whatever the times they were claimed
     * @param list<int> $excluded
     *
     * @return list<ClaimedUnit>
     *
     * @throws InvalidUsage
     */
    public function claim(string $workload, string $partition, string $runToken, int $leaseSeconds, int $size, int $floor, array $excluded): array
    {
        // Integers written in the statement: there may be more of them than parameters are allowed.
        $select = $this->dialect->sql(
            "SELECT id, unit_key, times_claimed, CASE WHEN leased_until IS NULL THEN 0 ELSE 1 END AS reclaimed FROM {table}
            WHERE workload = ? AND partition_key = ? AND state = 'pending' AND (leased_until IS NULL OR leased_until < {now}) {excluded}
            ORDER BY times_claimed, id LIMIT {limit} FOR UPDATE SKIP LOCKED",
            ['{excluded}' => $excluded === [] ? '' : 'AND id NOT IN (' . implode(', ', $excluded) . ')', '{limit}' => (string) $size],
        );

        return $this->db->ownTransaction('run', function () use ($select, $workload, $partition, $runToken, $leaseSeconds, $size, $floor): array {
            $units = $this->together($this->db->select($select, [$workload, $partition]), $size, $floor);
            if ($units !== []) {
                $this->db->execute($this->dialect->sql(
                    'UPDATE {table} SET run_token = ?, leased_until = {now} + {lease}, times_claimed = LEAST(times_claimed, 2147483646) + 1, last_transition_at = {now}
                    WHERE id IN ({ids})',
                    ['{lease}' => $this->dialect->seconds($leaseSeconds), '{ids}' => Dialect::list(count($units))],
                ), [$runToken, ...array_column($units, 'id')]);
            }

            return $units;
        });
    }

    public function complete(int $id, string $runToken, string $outcome, ?\Closure $write): bool
    {
        return $this->db->close(function () use ($id, $runToken, $outcome): bool {
            $closed = $this->db->execute($this->dialect->sql(
                "UPDATE {table} SET state = 'completed', outcome = ?, last_error = NULL, leased_until = NULL, completed_at = {now}, last_transition_at = {now}
                WHERE id = ? AND state = 'pending' AND run_token = ?",
            ), [$outcome, $id, $runToken]);
            if ($closed === 1) {
                return true;
            }
            // Lost to another run, or closed before by this one? The close keeps the token to tell them apart: still ours, and
            // not open. In a transaction of the user, a plain read of MySQL may show the row as it was before it was lost.
            $mine = $this->db->select($this->dialect->sql('SELECT unit_key FROM {table} WHERE id = ? AND run_token = ? {current}', [
                '{current}' => $this->dialect->mysql ? 'FOR SHARE' : '',
            ]), [$id, $runToken]);

            return $mine === [] ? false : throw InvalidUsage::completedTwice(Column::text($mine[0]['unit_key']));
        }, $write);
    }

    /**
     * Ends the chunk: what the work did not close is given back, with blame if it is in $reasons.
     *
     * @param non-empty-list<int> $ids     every unit of the chunk, also the completed ones
     * @param array<int, string>  $reasons by id
     *
     * @throws InvalidUsage
     */
    public function settle(array $ids, string $runToken, array $reasons): Settlement
    {
        $reasons = array_map(self::storable(...), $reasons);

        return $this->db->ownTransaction('run', function () use ($ids, $runToken, $reasons): Settlement {
            // MySQL waits for a locked row before looking at its token, and the close of another run may take long. So the
            // units already lost, which never come back, are left out before locking.
            $ours = array_map(static fn(array $row): int => Column::int($row['id']), $this->db->select($this->dialect->sql(
                'SELECT id FROM {table} WHERE id IN ({ids}) AND run_token = ?',
                ['{ids}' => Dialect::list(count($ids))],
            ), [...$ids, $runToken]));
            // This one waits. Skipping the locked rows would report as lost a unit that is still ours.
            $mine = $ours === [] ? [] : $this->db->select($this->dialect->sql(
                'SELECT id, state, CASE WHEN first_failed_at IS NULL THEN 1 ELSE 0 END AS never_failed FROM {table}
                WHERE id IN ({ids}) AND run_token = ? ORDER BY id FOR UPDATE',
                ['{ids}' => Dialect::list(count($ours))],
            ), [...$ours, $runToken]);

            $completed = $failed = $released = [];
            /** @var array<int|string, non-empty-list<int>> $byReason PHP turns the reason "422" into an integer key */
            $byReason = [];
            /** @var array<int|string, non-empty-list<int>> $news */
            $news = [];
            foreach ($mine as $row) {
                $id = Column::int($row['id']);
                if ($row['state'] === 'completed') {
                    $completed[] = $id;
                } elseif (! isset($reasons[$id])) {
                    $released[] = $id;
                } else {
                    $failed[] = $id;
                    $byReason[$reasons[$id]][] = $id;
                    if (Column::int($row['never_failed']) === 1) {
                        $news[$reasons[$id]][] = $id;
                    }
                }
            }
            foreach ($byReason as $reason => $units) {
                $this->db->execute($this->dialect->sql(
                    "UPDATE {table} SET run_token = NULL, leased_until = NULL, last_error = ?, first_failed_at = COALESCE(first_failed_at, {now}), last_transition_at = {now}
                    WHERE id IN ({ids}) AND state = 'pending'",
                    ['{ids}' => Dialect::list(count($units))],
                ), [(string) $reason, ...$units]);
            }
            if ($released !== []) {
                $this->db->execute($this->dialect->sql(
                    "UPDATE {table} SET run_token = NULL, leased_until = NULL, last_transition_at = {now} WHERE id IN ({ids}) AND state = 'pending'",
                    ['{ids}' => Dialect::list(count($released))],
                ), $released);
            }

            return new Settlement(
                $completed,
                $failed,
                $released,
                array_values(array_diff($ids, $completed, $failed, $released)),
                array_map(static fn(int|string $reason, array $units): array => [(string) $reason, $units], array_keys($news), $news),
            );
        });
    }

    /**
     * The first rows that may share a chunk. A unit that kills its worker takes the whole chunk with it: the more times one
     * was claimed, the fewer travel with it, until it goes alone.
     *
     * @param list<array<string, mixed>> $rows by times claimed
     *
     * @return list<ClaimedUnit>
     */
    private function together(array $rows, int $size, int $floor): array
    {
        $units = [];
        foreach ($rows as $i => $row) {
            $times = Column::int($row['times_claimed']);
            if ($i >= max($floor, $size >> $times)) {
                break;
            }
            $units[] = new ClaimedUnit(Column::int($row['id']), Column::text($row['unit_key']), max(1, min($times, 2_147_483_646) + 1), Column::int($row['reclaimed']) === 1);
        }

        return $units;
    }

    /** The text of an error comes from anywhere, and must never prevent the failure from being recorded. */
    private static function storable(string $reason): string
    {
        return mb_substr(str_replace("\0", '', mb_scrub($reason, 'UTF-8')), 0, self::MAX_REASON, 'UTF-8');
    }
}
