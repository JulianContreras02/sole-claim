<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\Contract;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Events\Dispatcher;
use SoleClaim\InvalidUsage;
use SoleClaim\Laravel\Internal\IlluminateSession;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Laravel\Support\ThroughLaravel;
use SoleClaim\Tests\Support\StoreTestCase;
use SoleClaim\Unit;

/** What only happens with a connection that Laravel manages: nested transactions, callbacks, reconnections. */
abstract class SessionContract extends StoreTestCase
{
    use ThroughLaravel;

    public function testATransactionInsideTheWritesIsPartOfTheClose(): void
    {
        $this->close(function (): void {
            $this->laravel()->transaction(fn() => $this->effect(1));
            try {
                $this->laravel()->transaction(function (): never {
                    $this->effect(2);
                    throw new \RuntimeException('only this one is undone');
                });
            } catch (\RuntimeException) {
            }
            self::assertSame([], $this->effects(), 'nothing is visible before the commit');
        });

        self::assertSame([[1], 'done', 0], [$this->effects(), $this->outcome(), $this->laravel()->transactionLevel()]);
    }

    public function testACallbackAfterCommitWaitsForTheClose(): void
    {
        $seen = new \ArrayObject();
        $this->close(function () use ($seen): void {
            $this->effect(1);
            $this->laravel()->afterCommit(fn() => $seen->append([$this->effects(), $this->outcome()]));
            self::assertCount(0, $seen);
        });

        self::assertSame([[[1], 'done']], $seen->getArrayCopy());
    }

    public function testACallbackAfterCommitIsForgottenIfTheWritesFail(): void
    {
        $called = false;
        $this->failToClose(function () use (&$called): never {
            $this->laravel()->afterCommit(static function () use (&$called): void {
                $called = true;
            });
            throw new \RuntimeException('boom');
        }, \RuntimeException::class);
        $this->laravel()->transaction(static fn() => null);

        self::assertFalse($called);
    }

    /** Its commit would only close the inner one, and complete() would say true about something that is not saved. */
    public function testWritesThatLeaveATransactionOpenAreRejected(): void
    {
        $e = $this->failToClose(function (): void {
            $this->laravel()->beginTransaction();
            $this->effect(1);
        }, InvalidUsage::class);

        self::assertStringContainsString('did not end it', $e->getMessage());
        self::assertSame([[], null, 0], [$this->effects(), $this->outcome(), $this->laravel()->transactionLevel()]);
        self::assertFalse($this->db->inTransaction());
    }

    public function testWritesThatEndTheTransactionOfTheUserAreRejected(): void
    {
        $this->laravel()->beginTransaction();
        $this->laravel()->beginTransaction();
        $e = $this->failToClose(function (): void {
            $this->laravel()->commit(); // Laravel only lowers its counter
        }, InvalidUsage::class);

        self::assertStringContainsString('ended the transaction', $e->getMessage());
        $this->laravel()->rollBack(0);
        self::assertNull($this->outcome());
    }

    public function testAFailureClosesWhatTheWritesLeftOpenAndNothingElse(): void
    {
        $this->laravel()->beginTransaction();
        $this->effect(1);
        $this->failToClose(function (): never {
            $this->laravel()->beginTransaction();
            $this->effect(2);
            throw new \RuntimeException('boom');
        }, \RuntimeException::class);

        self::assertSame(1, $this->laravel()->transactionLevel());
        $this->laravel()->commit();
        self::assertSame([[1], null], [$this->effects(), $this->outcome()]);
    }

    /** If Laravel knew that the transaction is over, it would skip the COMMIT without a word. */
    public function testIfTheWholeTransactionHadToGoTheUserIsTold(): void
    {
        $this->expectException(\PDOException::class);
        try {
            $this->laravel()->transaction(function (): void {
                $this->effect(1);
                $this->db->exec('SAVEPOINT of_the_user');
                $this->failToClose(function (): never {
                    $this->db->exec('ROLLBACK TO SAVEPOINT of_the_user');
                    $this->effect(2);
                    throw new \RuntimeException('boom');
                }, \RuntimeException::class);
            });
        } finally {
            self::assertSame([[], null, 0], [$this->effects(), $this->outcome(), $this->laravel()->transactionLevel()]);
        }
    }

    /** After losing the connection, Laravel would repeat a statement outside a transaction that it does not know. */
    public function testATransactionOpenedBehindLaravelIsRefused(): void
    {
        foreach ([$this->db->beginTransaction(...), fn() => $this->db->exec('BEGIN')] as $open) {
            $open();
            $e = $this->failToClose(fn() => $this->effect(1), InvalidUsage::class);
            self::assertStringContainsString('DB::transaction()', $e->getMessage());
            self::assertTrue($this->db->inTransaction(), 'it is not ours to end');
            $this->db->exec('ROLLBACK');
            self::assertSame([[], null], [$this->effects(), $this->outcome()]);

            $open();
            try {
                (void) $this->soleClaim->register($this->work, Source::iterable(['b' => 'p']));
                self::fail('It must throw.');
            } catch (InvalidUsage $e) {
                self::assertStringContainsString('register() was called inside an open transaction', $e->getMessage());
            }
            $this->db->exec('ROLLBACK');
        }
    }

    public function testATransactionOpenedBehindLaravelAndForgottenIsUndone(): void
    {
        $this->registered();
        try {
            $this->soleClaim->run($this->work, 'p', 60, function (): void {
                $this->db->beginTransaction();
                $this->effect(1);
            });
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('still open', $e->getMessage());
        }

        self::assertFalse($this->db->inTransaction());
        self::assertSame([], $this->effects());
    }

    // ---- connections that die

    public function testItReconnectsAfterLosingAnIdleConnection(): void
    {
        $this->cut();
        self::assertSame(1, $this->soleClaim->register($this->work, Source::iterable(['a' => 'p']))->registered);
        $this->cut();
        $this->laravel()->disconnect();
        self::assertSame(1, $this->soleClaim->run($this->work, 'p', 60, function (array $units): void {
            $this->cut(); // during the external call
            self::assertTrue($units[0]->complete('done', fn() => $this->laravel()->statement("INSERT INTO {$this->table}_effects (id) VALUES (1)")));
            $this->cut();
        })->completed);

        self::assertSame([[1], 'done'], [$this->effects(), $this->outcome()]);
    }

    /** The isolation level is asked for before the transaction starts, and that is the first thing to fail. */
    public function testAnOwnTransactionReconnects(): void
    {
        $this->cut();

        $connection = $this->connectionOn($this->db);
        $seen = $connection->ownTransaction('run', function () use ($connection): array {
            $before = $connection->select("SELECT id FROM {$this->table}_effects");
            static::engine()->connect()->exec("INSERT INTO {$this->table}_effects (id) VALUES (1)");

            return [$before, $connection->select("SELECT id FROM {$this->table}_effects")];
        });
        self::assertSame([[], [['id' => 1]]], $seen, 'READ COMMITTED, also in the new connection');
    }

    /** READ COMMITTED is only for the transactions of the library: the writes of the user run as their connection says. */
    public function testTheWritesKeepTheIsolationLevelOfTheConnection(): void
    {
        $this->close(function (): void {
            self::assertSame([], $this->rows("SELECT id FROM {$this->table}_effects"));
            static::engine()->connect()->exec("INSERT INTO {$this->table}_effects (id) VALUES (1)");
            self::assertCount(static::onMySql() ? 0 : 1, $this->rows("SELECT id FROM {$this->table}_effects"), 'MySQL starts with REPEATABLE READ');
        });
    }

    public function testBeginNeverReplacesATransactionThatIsAlreadyOpen(): void
    {
        $this->db->exec('BEGIN');
        $this->effect(1);
        try {
            new IlluminateSession(fn(): Connection => $this->laravel(), static fn(): null => null)->begin(readCommitted: true);
            self::fail('It must throw.');
        } catch (\PDOException) {
        }

        self::assertTrue($this->db->inTransaction());
        $this->db->exec('COMMIT');
        self::assertSame([1], $this->effects());
    }

    public function testNothingIsRepeatedOutsideATransactionThatWasLost(): void
    {
        $writes = 0;
        $this->failToClose(function () use (&$writes): void {
            $writes++;
            $this->cut();
            $this->laravel()->statement("INSERT INTO {$this->table}_effects (id) VALUES (1)");
        }, \PDOException::class);

        self::assertSame([1, [], null, 0], [$writes, $this->effects(), $this->outcome(), $this->laravel()->transactionLevel()]);
        $this->close(fn() => $this->laravel()->statement("INSERT INTO {$this->table}_effects (id) VALUES (2)"));
        self::assertSame([[2], 'done'], [$this->effects(), $this->outcome()]);
    }

    public function testWritesThatReconnectAreRejected(): void
    {
        $e = $this->failToClose(function (): void {
            $this->laravel()->reconnect();
            $this->laravel()->beginTransaction();
        }, InvalidUsage::class);

        self::assertStringContainsString('ended the transaction', $e->getMessage());
        self::assertSame([null, 0], [$this->outcome(), $this->laravel()->transactionLevel()]);
    }

    public function testATransactionLostWithItsConnectionIsNotLeftOpen(): void
    {
        $this->registered();
        try {
            $this->soleClaim->run($this->work, 'p', 60, function (): void {
                $this->laravel()->beginTransaction();
                $this->cut();
            });
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('still open', $e->getMessage());
        }

        self::assertSame(0, $this->laravel()->transactionLevel());
        self::assertSame(1, $this->soleClaim->status($this->work)[0]->failed, 'it reconnected and settled');
    }

    // ---- how the application configured its connection

    public function testItAlwaysReadsFromThePrimary(): void
    {
        $this->laravel()->setReadPdo(static fn() => self::fail('It must not read from a replica.'));
        $this->registered();

        self::assertCount(1, $this->soleClaim->claimable($this->work));
        self::assertSame(1, $this->soleClaim->run($this->work, 'p', 60, static fn(array $units) => array_walk($units, static fn(Unit $unit): bool => $unit->completeWithoutWriting('done')))->completed);
    }

    public function testAPdoThatDoesNotThrowIsRefused(): void
    {
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);

        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('PDO must throw its errors');
        $this->soleClaim->claimable($this->work);
    }

    public function testItsStatementsAreSeenByTheListenersOfTheApplication(): void
    {
        $this->laravel()->enableQueryLog();
        $this->registered();

        $log = implode("\n", array_column($this->laravel()->getQueryLog(), 'query'));
        self::assertStringContainsString("INSERT INTO {$this->table}", $log);
        self::assertStringContainsString('SELECT', $log);
    }

    /** An application with row level security asks for its tenant as soon as a transaction starts. */
    public function testAListenerMayQueryAsSoonAsATransactionStarts(): void
    {
        $events = new Dispatcher();
        $events->listen(TransactionBeginning::class, fn() => $this->laravel()->select('SELECT 1'));
        $this->laravel()->setEventDispatcher($events);
        $this->registered();

        self::assertCount(1, $this->soleClaim->claimable($this->work));
    }

    private function registered(): void
    {
        self::assertSame(1, $this->soleClaim->register($this->work, Source::iterable(['a' => 'p']))->registered);
    }

    /** Closes unit "a" the way the core does, without the run around it. */
    private function close(\Closure $write): void
    {
        self::assertTrue($this->connectionOn($this->db)->close($this->guard(), $write));
    }

    /**
     * @template T of \Throwable
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function failToClose(\Closure $write, string $class): \Throwable
    {
        try {
            $this->connectionOn($this->db)->close($this->guard(), $write);
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());

            return $e;
        }
        self::fail('It must throw.');
    }

    /** @return \Closure(): bool */
    private function guard(): \Closure
    {
        $db = static::engine()->connect();
        if ($this->rows("SELECT id FROM {$this->table}", db: $db) === []) {
            (void) SoleClaim::usingPdo($db, $this->table)->register($this->work, Source::iterable(['a' => 'p']));
        }

        return fn(): bool => $this->connectionOn($this->db)->execute("UPDATE {$this->table} SET state = 'completed', outcome = 'done' WHERE unit_key = 'a' AND state = 'pending'") === 1;
    }

    private function outcome(): mixed
    {
        return $this->rows("SELECT outcome FROM {$this->table} WHERE unit_key = 'a'", db: static::engine()->connect())[0]['outcome'];
    }

    /** Ends the session on the server, as a restart or an idle timeout would. */
    private function cut(): void
    {
        $id = $this->laravel()->scalar(static::onMySql() ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()');
        self::assertIsInt($id);
        $server = static::engine()->connect();
        $server->exec(static::onMySql() ? "KILL $id" : "SELECT pg_terminate_backend($id)");
        $alive = static::onMySql() ? "SELECT 1 FROM information_schema.processlist WHERE id = $id" : "SELECT 1 FROM pg_stat_activity WHERE pid = $id";
        while ($this->rows($alive, db: $server) !== []) {
            usleep(1_000);
        }
    }
}
