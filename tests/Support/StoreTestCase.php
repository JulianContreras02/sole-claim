<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Workload;

/** Tests of the public API with its real tables. */
abstract class StoreTestCase extends EngineTestCase
{
    protected const string LONG = 'ñ'; // two bytes: lengths are counted in characters

    protected SoleClaim $soleClaim;

    protected Workload $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->soleClaim = $this->on($this->db);
        $this->work = new Workload('w', chunkSize: 10, worstChunkSeconds: 10, leaseSeconds: 60);
    }

    protected function on(\PDO $db, ?LoggerInterface $logger = null, ?EventDispatcherInterface $events = null): SoleClaim
    {
        return SoleClaim::usingPdo($db, $this->table, $logger, $events);
    }

    /**
     * A source query out of literal rows. The position is the sort key.
     *
     * @param list<array{scalar|null, scalar|null}> $rows
     */
    protected function literal(array $rows): Source
    {
        $text = static::onMySql() ? 'CONVERT(? USING utf8mb4)' : 'CAST(? AS text)';
        $selects = $params = [];
        foreach ($rows as $i => [$unit, $partition]) {
            $selects[] = "SELECT $text AS unit_key, $text AS partition_key, $i AS sort_key";
            array_push($params, $unit, $partition);
        }

        return Source::query(implode(' UNION ALL ', $selects), $params);
    }

    /** @return array<array-key, mixed> unit => partition, as stored */
    protected function stored(): array
    {
        return array_column($this->rows("SELECT unit_key, partition_key FROM {$this->table} ORDER BY id"), 'partition_key', 'unit_key');
    }
}
