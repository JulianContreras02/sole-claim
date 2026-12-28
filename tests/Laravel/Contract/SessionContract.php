<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\Contract;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Events\Dispatcher;
use SoleClaim\Internal\Connection as Core;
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

    // ---- code of the application that runs in the middle: listeners

    /**
     * After an error, PostgreSQL answers a COMMIT by undoing everything, without complaint. MySQL does the same after a
     * deadlock. If a listener caught that error, only asking the database shows it.
     */
    public function testNothingIsReportedAsSavedIfAListenerHidThatItWasUndone(): void
    {
        $guard = $this->guard();
        $this->prepareDeadlock();
        $this->listen(QueryExecuted::class, $this->undoInSilence(...));

        foreach ([
            static fn(Core $connection): bool => $connection->close($guard, null),
            static fn(Core $connection): bool => $connection->ownTransaction('run', $guard),
        ] as $transaction) {
            try {
                $transaction($this->connectionOn($this->db));
                self::fail('It must throw.');
            } catch (InvalidUsage $e) {
                self::assertStringContainsString('undone before its commit', $e->getMessage());
            }
            self::assertSame([null, 0, false], [$this->outcome(), $this->laravel()->transactionLevel(), $this->db->inTransaction()]);
        }
    }

    /** The last moment there is. MySQL has no way to ask what became of a transaction: a known limit, written down here. */
    public function testNorIfItWasUndoneJustBeforeTheCommit(): void
    {
        $this->prepareDeadlock();
        $this->listen(TransactionCommitting::class, $this->undoInSilence(...));
        if (static::onMySql()) {
            $this->close(fn() => $this->effect(1));
        } else {
            $e = $this->failToClose(fn() => $this->effect(1), InvalidUsage::class);
            self::assertStringContainsString('undone before its commit', $e->getMessage());
        }
        $this->clearDeadlock();

        self::assertSame([[], null], [$this->effects(), $this->outcome()]);
    }

    public function testAListenerOfTheCommitThatDoesNoHarmChangesNothing(): void
    {
        $this->listen(TransactionCommitting::class, fn() => $this->laravel()->select('SELECT 1'));
        $this->close(fn() => $this->effect(1));

        self::assertSame([[1], 'done'], [$this->effects(), $this->outcome()]);
    }

    public function testAListenerThatFailsAsTheTransactionStartsDoesNotLeaveItOpen(): void
    {
        $this->listen(TransactionBeginning::class, static fn() => throw new \RuntimeException('boom'));
        $this->failToClose(fn() => $this->effect(1), \RuntimeException::class);

        self::assertSame([0, false], [$this->laravel()->transactionLevel(), $this->db->inTransaction()]);
    }

    /** It is saved: doing it again would find the work already done and say that it belongs to someone else. */
    public function testNothingIsRepeatedAfterItsCommit(): void
    {
        $guard = $this->guard();
        $this->listen(TransactionCommitted::class, static function (): never {
            $deadlock = new \PDOException('of the listener');
            $deadlock->errorInfo = ['40001', 0, ''];
            throw $deadlock;
        });
        foreach (['close', 'ownTransaction'] as $method) {
            $times = 0;
            $once = static function () use (&$times, $guard): bool {
                $times++;

                return $guard();
            };
            try {
                $connection = $this->connectionOn($this->db);
                $method === 'close' ? $connection->close($once, null) : $connection->ownTransaction('run', $once);
                self::fail('It must throw.');
            } catch (\PDOException $e) {
                self::assertSame('of the listener', $e->getMessage());
            }
            self::assertSame([1, 'done', 0], [$times, $this->outcome(), $this->laravel()->transactionLevel()]);
        }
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

    /** With a persistent PDO the new connection is the same session: the savepoint is still there, but Laravel would not commit. */
    public function testWritesThatReconnectToTheSameSessionAreRejected(): void
    {
        $e = $this->failToClose(function (): void {
            $this->laravel()->setPdo($this->db);
            $this->effect(1);
        }, InvalidUsage::class);

        self::assertStringContainsString('ended the transaction', $e->getMessage());
        self::assertSame([[], null, false], [$this->effects(), $this->outcome(), $this->db->inTransaction()]);
    }

    /** The first releases of Laravel 13 keep the dead PDO after a DB::transaction() of the user, and it says that it is in one. */
    public function testATransactionThatDiedWithItsConnectionIsNotJoined(): void
    {
        $this->db->beginTransaction();
        $this->cut();
        $this->close(fn() => $this->laravel()->statement("INSERT INTO {$this->table}_effects (id) VALUES (1)"));

        self::assertSame([[1], 'done'], [$this->effects(), $this->outcome()]);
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

    /** @param class-string $event */
    private function listen(string $event, \Closure $listener): void
    {
        $this->guard(); // registers the unit first, without the listener
        $events = new Dispatcher();
        $events->listen($event, $listener);
        $this->laravel()->setEventDispatcher($events);
    }

    private function undoInSilence(): void
    {
        try {
            $this->sufferDeadlock();
        } catch (\PDOException) {
        }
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
