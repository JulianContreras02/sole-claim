<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

use SoleClaim\InvalidRow;
use SoleClaim\InvalidUsage;
use SoleClaim\Registration;
use SoleClaim\Source;

/**
 * @internal Records new units. Exclusion comes from the unique key alone: no lock, and any number of processes at once.
 *
 * Each round reads which units are new without locking anything, and then inserts them. Two processes may see the same new
 * unit; only one inserts it.
 */
final readonly class SqlRegistrar
{
    private const int MAX_KEY = 255;

    private const int MAX_INVALID = 100;

    /** Every round of a query reads the source again: large rounds. */
    private const int QUERY_ROUND = 10_000;

    /** Pairs sent at once, and rows per INSERT. */
    private const int BATCH = 1_000;

    public function __construct(private Connection $db, private Dialect $dialect) {}

    /**
     * @param int<1, max>|null $limit
     *
     * @throws InvalidUsage
     */
    public function register(string $workload, Source $source, ?int $limit): Registration
    {
        return $source->sql !== null
            ? $this->fromQuery($workload, $source->sql, $source->params, $limit ?? PHP_INT_MAX)
            : $this->fromPairs($workload, $source->pairs ?? [], $limit ?? PHP_INT_MAX);
    }

    /** @param list<scalar|null> $params */
    private function fromQuery(string $workload, string $sql, array $params, int $limit): Registration
    {
        try {
            $registered = $this->rounds($workload, $sql, $params, self::QUERY_ROUND, $limit);
            $invalid = $this->db->select($this->dialect->sql(
                'SELECT {unit} AS unit_key, {partition} AS partition_key FROM ({source}
                ) s WHERE ({valid}) IS NOT TRUE LIMIT {limit}',
                [
                    // MySQL: as it is, because the conversion of invalid text is NULL.
                    '{unit}' => $this->dialect->mysql ? 's.unit_key' : 's.unit_key::text',
                    '{partition}' => $this->dialect->mysql ? 's.partition_key' : 's.partition_key::text',
                    '{source}' => $sql,
                    '{valid}' => $this->valid('s.unit_key') . ' AND ' . $this->valid('s.partition_key'),
                    '{limit}' => (string) (self::MAX_INVALID + 1),
                ],
            ), $params);
        } catch (\Throwable $e) {
            throw self::missesAColumn($e) ? InvalidUsage::sourceColumns($e) : $e;
        }

        return self::registration($registered, array_map(
            static fn(array $row): InvalidRow => self::invalid(self::string($row['unit_key']), self::string($row['partition_key'])),
            $invalid,
        ));
    }

    /** @param iterable<int|string|null, int|string|null> $pairs */
    private function fromPairs(string $workload, iterable $pairs, int $limit): Registration
    {
        $registered = 0;
        $batch = $invalid = [];
        foreach ($pairs as $unit => $partition) {
            // PHP turns the array key "7" into an integer.
            $unit = self::string($unit);
            $partition = self::string($partition);
            if (Text::problem($unit, self::MAX_KEY) !== null || Text::problem($partition, self::MAX_KEY) !== null) {
                if (count($invalid) <= self::MAX_INVALID) {
                    $invalid[] = self::invalid($unit, $partition);
                }

                continue;
            }
            $batch[] = [$unit, $partition];
            if (count($batch) === self::BATCH) {
                $registered += $this->batch($workload, $batch, $limit - $registered);
                $batch = [];
                if ($registered >= $limit) {
                    break;
                }
            }
        }
        if ($batch !== []) {
            $registered += $this->batch($workload, $batch, $limit - $registered);
        }

        return self::registration($registered, $invalid);
    }

    /** @param non-empty-list<array{string|null, string|null}> $pairs */
    private function batch(string $workload, array $pairs, int $limit): int
    {
        // One parameter whatever the size, and pure ASCII: the encoding of the connection cannot touch it.
        $json = json_encode($pairs, JSON_THROW_ON_ERROR);
        $source = $this->dialect->mysql
            ? "SELECT j.k AS unit_key, j.p AS partition_key, j.n AS sort_key FROM JSON_TABLE(?, '$[*]' COLUMNS (n FOR ORDINALITY,
                k VARCHAR(255) CHARACTER SET utf8mb4 PATH '$[0]', p VARCHAR(255) CHARACTER SET utf8mb4 PATH '$[1]')) j"
            : 'SELECT j.pair ->> 0 AS unit_key, j.pair ->> 1 AS partition_key, j.n AS sort_key
                FROM json_array_elements(CAST(? AS json)) WITH ORDINALITY AS j(pair, n)';

        return $this->rounds($workload, $source, [$json], count($pairs), $limit, rows: count($pairs));
    }

    /**
     * Until the source has nothing new or the limit is reached.
     *
     * @param list<scalar|null> $params
     * @param int|null          $rows   of the source, if known: after a round that large there is nothing else
     *
     * @throws InvalidUsage
     */
    private function rounds(string $workload, string $source, array $params, int $size, int $limit, ?int $rows = null): int
    {
        $registered = 0;
        $notInserted = [];
        do {
            $want = min($size, $limit - $registered);
            [$offered, $inserted] = $this->round($workload, $source, $params, $want);
            $registered += $inserted;
            // Another process may have inserted all of them first, but then they are not offered again.
            $stuck = array_intersect($notInserted, $offered);
            if ($inserted === 0 && $stuck !== []) {
                throw InvalidUsage::keysMixedUp(reset($stuck));
            }
            $notInserted = $inserted === 0 ? $offered : [];
        } while (count($offered) === $want && $registered < $limit && $want !== $rows);

        return $registered;
    }

    /**
     * @param list<scalar|null> $params
     *
     * @return array{list<string>, int} units of the source that looked new, up to $want, and how many really were
     */
    private function round(string $workload, string $source, array $params, int $want): array
    {
        $select = $this->dialect->mysql
            ? 'SELECT {unit} AS unit_key, {partition} AS partition_key FROM ({source}
                ) s LEFT JOIN {table} u ON u.workload = ? AND u.unit_key = {unit} WHERE u.id IS NULL AND {valid} ORDER BY s.sort_key LIMIT {limit}'
            // PostgreSQL: a scalar subquery probes the index. Its anti-joins may read the whole table instead.
            : 'SELECT {unit} AS unit_key, {partition} AS partition_key FROM ({source}
                ) s WHERE (SELECT 1 FROM {table} u WHERE u.workload = ? AND u.unit_key = {unit}) IS NULL AND {valid} ORDER BY s.sort_key LIMIT {limit}';
        $select = $this->dialect->sql($select, [
            '{unit}' => $this->dialect->text('s.unit_key'),
            '{partition}' => $this->dialect->text('s.partition_key'),
            '{source}' => $source,
            '{valid}' => $this->valid('s.unit_key') . ' AND ' . $this->valid('s.partition_key'),
            '{limit}' => (string) $want,
        ]);

        return $this->db->ownTransaction('register', function () use ($select, $params, $workload): array {
            if (! $this->dialect->mysql) {
                $this->db->execute('SET LOCAL jit = off'); // compiling costs more than the query
            }
            $offered = $this->db->select($select, [...$params, $workload]);

            return [array_map(Column::text(...), array_column($offered, 'unit_key')), $this->insert($workload, $offered)];
        });
    }

    /** @param list<array<string, mixed>> $offered */
    private function insert(string $workload, array $offered): int
    {
        $partitions = [];
        foreach ($offered as $row) {
            $partitions[' ' . self::string($row['unit_key'])] ??= self::string($row['partition_key']); // the first one wins; the space keeps "7" a string
        }
        // Always in the order of the unique index: two registrations then wait for each other instead of deadlocking.
        ksort($partitions, SORT_STRING);
        $inserted = 0;
        foreach (array_chunk($partitions, self::BATCH, preserve_keys: true) as $chunk) {
            $inserted += $this->insertChunk($workload, $chunk);
        }

        return $inserted;
    }

    /** @param array<string, string|null> $partitions by unit, after a space */
    private function insertChunk(string $workload, array $partitions): int
    {
        $units = array_map(static fn(string $unit): string => substr($unit, 1), array_keys($partitions));
        $partitions = array_values($partitions);
        $params = [];
        if (! $this->dialect->mysql) {
            foreach ($units as $i => $unit) {
                array_push($params, $workload, $unit, $partitions[$i]);
            }

            return $this->db->execute($this->dialect->sql(
                'INSERT INTO {table} (workload, unit_key, partition_key, registered_at, last_transition_at) VALUES {rows}
                ON CONFLICT (workload, unit_key) DO NOTHING',
                ['{rows}' => Dialect::list(count($units), $this->dialect->sql('(?, ?, ?, {now}, {now})'))],
            ), $params);
        }

        // MySQL: the affected rows depend on an option of the user's connection (FOUND_ROWS), so the rows are marked and
        // counted. INSERT IGNORE would also silence other errors, such as a key that does not fit.
        $mark = bin2hex(random_bytes(16));
        foreach ($units as $i => $unit) {
            array_push($params, $workload, $unit, $partitions[$i], $mark);
        }
        $this->db->execute($this->dialect->sql(
            'INSERT INTO {table} (workload, unit_key, partition_key, run_token, registered_at, last_transition_at) VALUES {rows}
            ON DUPLICATE KEY UPDATE workload = {table}.workload',
            ['{rows}' => Dialect::list(count($units), $this->dialect->sql('(?, ?, ?, ?, {now}, {now})'))],
        ), $params);

        return Column::int($this->db->select($this->dialect->sql(
            'SELECT COUNT(*) AS n FROM {table} WHERE workload = ? AND unit_key IN ({units}) AND run_token = ?',
            ['{units}' => Dialect::list(count($units))],
        ), [$workload, ...$units, $mark])[0]['n']);
    }

    /** The SQL side of {@see Text::problem()}. NULL if the text is invalid. */
    private function valid(string $column): string
    {
        $text = $this->dialect->text($column);

        return "CHAR_LENGTH($text) BETWEEN 1 AND " . self::MAX_KEY . ($this->dialect->mysql ? " AND LOCATE(CHAR(0 USING utf8mb4), $text) = 0" : '');
    }

    private static function invalid(?string $unit, ?string $partition): InvalidRow
    {
        $problem = Text::problem($unit, self::MAX_KEY);

        return new InvalidRow($unit, $partition, $problem !== null ? "unit_key $problem" : 'partition_key ' . Text::problem($partition, self::MAX_KEY));
    }

    /** @param list<InvalidRow> $invalid up to one more than what is returned */
    private static function registration(int $registered, array $invalid): Registration
    {
        return new Registration(max(0, $registered), array_slice($invalid, 0, self::MAX_INVALID), count($invalid) > self::MAX_INVALID);
    }

    /** Ours, "s.unit_key" and the like, and not a column that the user's own query fails to find. */
    private static function missesAColumn(\Throwable $e): bool
    {
        return in_array(EngineError::sqlState($e), ['42S22', '42703'], true)
            && preg_match('/\bs\.(unit_key|partition_key|sort_key)\b/', EngineError::message($e)) === 1;
    }

    private static function string(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
