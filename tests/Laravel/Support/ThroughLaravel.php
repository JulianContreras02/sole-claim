<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\Support;

use Illuminate\Database\Connection as Illuminate;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SoleClaim\Internal\Connection;
use SoleClaim\Internal\SqlConnection;
use SoleClaim\Laravel\Internal\IlluminateSession;
use SoleClaim\SoleClaim;

/** Runs the tests of the core through a Laravel connection, on the same PDO. Whatever the core promises, the bridge does too. */
trait ThroughLaravel
{
    /** @var \WeakMap<\PDO, Illuminate>|null */
    private ?\WeakMap $laravel = null;

    /** A connection points to its PDO: without this, a transaction that a test left open would outlive it and block the next one. */
    protected function tearDown(): void
    {
        foreach ($this->laravel ?? [] as $connection) {
            $connection->disconnect();
        }
        $this->laravel = null;
        parent::tearDown();
    }

    protected function laravel(?\PDO $db = null): Illuminate
    {
        $db ??= $this->db;
        $this->laravel ??= new \WeakMap();
        if (! isset($this->laravel[$db])) {
            $class = static::onMySql() ? MySqlConnection::class : PostgresConnection::class;
            $connection = new $class($db, 'sole_claim', '', ['name' => 'tests', 'driver' => static::engine()->value]);
            $connection->setTransactionManager(new DatabaseTransactionsManager());
            $connection->setReconnector(static function (Illuminate $lost): void {
                $lost->setPdo(static::engine()->connect());
            });
            $this->laravel[$db] = $connection;
        }

        return $this->laravel[$db];
    }

    protected function connectionOn(\PDO $db): Connection
    {
        $connection = $this->laravel($db);

        return new SqlConnection(new IlluminateSession(static fn(): Illuminate => $connection, static fn(): null => null));
    }

    protected function on(\PDO $db, ?LoggerInterface $logger = null, ?EventDispatcherInterface $events = null): SoleClaim
    {
        return new SoleClaim($this->connectionOn($db), $this->table, $logger, $events);
    }

    protected function begin(): void
    {
        $this->laravel()->beginTransaction();
    }

    protected function commit(): void
    {
        $this->laravel()->commit();
    }

    protected function rollBack(): void
    {
        $this->laravel()->rollBack();
    }
}
