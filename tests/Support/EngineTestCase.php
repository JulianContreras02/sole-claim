<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

use PHPUnit\Framework\TestCase;
use SoleClaim\Internal\Connection;
use SoleClaim\Internal\PdoSession;
use SoleClaim\Internal\SqlConnection;

/** Tests against a real engine. Each contract runs once per engine, through a subclass in tests/MySql and another in tests/PgSql. */
abstract class EngineTestCase extends TestCase
{
    protected \PDO $db;

    protected string $table;

    /** @var array<string, true> */
    private static array $migrated = [];

    abstract protected static function engine(): Engine;

    protected function setUp(): void
    {
        $this->db = static::engine()->connect();
        $this->table = Engine::table();
        if (! isset(self::$migrated[static::engine()->value])) {
            static::engine()->migrate($this->db);
            self::$migrated[static::engine()->value] = true;
        }
        $this->db->exec("DELETE FROM {$this->table}");
        $this->db->exec("DELETE FROM {$this->table}_effects");
    }

    protected static function onMySql(): bool
    {
        return static::engine() === Engine::MySql;
    }

    /** How the library reaches the database. The tests of the bridge go through Laravel. */
    protected function connectionOn(\PDO $db): Connection
    {
        return new SqlConnection(new PdoSession($db));
    }

    /** A transaction of the user, on $this->db. */
    protected function begin(): void
    {
        $this->db->beginTransaction();
    }

    protected function commit(): void
    {
        $this->db->commit();
    }

    protected function rollBack(): void
    {
        $this->db->rollBack();
    }

    /**
     * @param list<scalar|null> $params
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(string $sql, array $params = [], ?\PDO $db = null): array
    {
        $statement = ($db ?? $this->db)->prepare($sql);
        $statement->execute($params);

        /** @var list<array<string, mixed>> */
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return list<int> ids of the effects that a session of its own can see, that is, the committed ones */
    protected function effects(): array
    {
        /** @var list<int|numeric-string> $ids */
        $ids = array_column($this->rows("SELECT id FROM {$this->table}_effects ORDER BY id", db: static::engine()->connect()), 'id');

        return array_map(intval(...), $ids);
    }

    protected function effect(int $id): void
    {
        $this->db->exec("INSERT INTO {$this->table}_effects (id, note) VALUES ($id, 'x')");
    }

    /**
     * Makes the connection under test the victim of a real deadlock, then returns. The rival lives in another process and
     * holds effect 902 while it waits for 901, which $this->db must already hold through {@see self::prepareDeadlock()}.
     *
     * @throws \PDOException always: the deadlock error, as the engine gives it
     */
    protected function sufferDeadlock(): never
    {
        $this->db->exec("UPDATE {$this->table}_effects SET note = 'mine' WHERE id = 901");
        $rival = Background::run(function (\Closure $ready): void {
            $db = static::engine()->connect();
            if (static::onMySql()) {
                $db->beginTransaction();
                // The victim is the transaction that changed fewer rows.
                $db->exec("UPDATE {$this->table}_effects SET note = 'rival' WHERE id BETWEEN 902 AND 990");
            } else {
                $db->exec("SET deadlock_timeout = '20s'"); // the victim is the first one to look
                $db->beginTransaction();
                $db->exec("UPDATE {$this->table}_effects SET note = 'rival' WHERE id = 902");
            }
            $ready();
            $db->exec("UPDATE {$this->table}_effects SET note = 'rival' WHERE id = 901");
            $db->rollBack();
        });
        try {
            $this->db->exec("UPDATE {$this->table}_effects SET note = 'mine' WHERE id = 902");
        } finally {
            $rival->wait();
        }

        throw new \LogicException('The deadlock did not happen.');
    }

    /** Rows for {@see self::sufferDeadlock()}. Call it before opening the transaction. */
    protected function prepareDeadlock(): void
    {
        $rows = implode(',', array_map(static fn(int $id): string => "($id, 'x')", range(901, 990)));
        $this->db->exec("INSERT INTO {$this->table}_effects (id, note) VALUES $rows");
        if (! static::onMySql()) {
            $this->db->exec("SET deadlock_timeout = '50ms'");
        }
    }

    /** Rows of the user's table, without those of the deadlock. */
    protected function clearDeadlock(): void
    {
        static::engine()->connect()->exec("DELETE FROM {$this->table}_effects WHERE id >= 900");
    }
}
