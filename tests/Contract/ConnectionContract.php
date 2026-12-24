<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Contract;

use SoleClaim\Internal\Connection;
use SoleClaim\Internal\EngineError;
use SoleClaim\Internal\Platform;
use SoleClaim\Internal\SqlConnection;
use SoleClaim\InvalidUsage;
use SoleClaim\Tests\Support\EngineTestCase;

abstract class ConnectionContract extends EngineTestCase
{
    protected function connection(): Connection
    {
        return $this->connectionOn($this->db);
    }

    public function testItKnowsItsEngine(): void
    {
        self::assertSame(static::onMySql() ? Platform::MySql : Platform::PostgreSql, $this->connection()->platform());
    }

    public function testItReportsAffectedRowsAndReturnsRowsByColumnName(): void
    {
        $db = $this->connection();

        self::assertSame(2, $db->ownTransaction('test', fn(): int => $db->execute("INSERT INTO {$this->table}_effects (id, note) VALUES (?, ?), (?, ?)", [1, 'a', 2, null])));
        self::assertSame([['note' => 'a'], ['note' => null]], $db->select("SELECT note FROM {$this->table}_effects ORDER BY id"));
    }

    public function testBooleansKeepTheirMeaning(): void
    {
        $sql = 'SELECT CASE WHEN ' . (static::onMySql() ? '?' : 'CAST(? AS boolean)') . " THEN 'yes' ELSE 'no' END AS answer";

        self::assertSame([['answer' => 'no']], $this->connection()->select($sql, [false]));
        self::assertSame([['answer' => 'yes']], $this->connection()->select($sql, [true]));
    }

    public function testAnIntegerIsSentAsSuch(): void
    {
        self::assertCount(1, $this->connection()->select('SELECT 1 AS one LIMIT ?', [1]));
    }

    // ---- close: the guard and the user's writes

    public function testTheCloseCommitsTheGuardAndTheWritesTogether(): void
    {
        self::assertTrue($this->connection()->close($this->guard(1), function (): void {
            $this->effect(2);
            self::assertSame([], $this->effects(), 'nothing is visible before the commit');
        }));

        self::assertSame([1, 2], $this->effects());
        self::assertFalse($this->db->inTransaction());
    }

    public function testTheWritesDoNotRunIfTheGuardSaysNo(): void
    {
        $ran = false;

        self::assertFalse($this->connection()->close(static fn(): bool => false, static function () use (&$ran): void {
            $ran = true;
        }));
        self::assertFalse($ran);
        self::assertFalse($this->db->inTransaction());
    }

    /** READ COMMITTED is only for the transactions of the library: the writes of the user run as their connection says. */
    public function testTheWritesKeepTheIsolationLevelOfTheConnection(): void
    {
        self::assertTrue($this->connection()->close($this->guard(1), function (): void {
            $others = "SELECT id FROM {$this->table}_effects WHERE id > 1";
            self::assertSame([], $this->rows($others));
            static::engine()->connect()->exec("INSERT INTO {$this->table}_effects (id) VALUES (2)");
            self::assertCount(static::onMySql() ? 0 : 1, $this->rows($others), 'MySQL starts with REPEATABLE READ');
        }));
    }

    public function testAnExceptionInTheWritesUndoesTheGuardToo(): void
    {
        $boom = new \RuntimeException('boom');

        try {
            $this->connection()->close($this->guard(1), static fn() => throw $boom);
            self::fail('It must throw.');
        } catch (\RuntimeException $e) {
            self::assertSame($boom, $e);
        }
        self::assertSame([], $this->effects());
        self::assertFalse($this->db->inTransaction());
    }

    public function testInsideATransactionOfTheUserNothingIsCommittedOnItsOwn(): void
    {
        $this->begin();
        $this->effect(1);

        self::assertTrue($this->connection()->close($this->guard(2), fn() => $this->effect(3)));
        self::assertTrue($this->db->inTransaction());
        self::assertSame([], $this->effects());

        $this->commit();
        self::assertSame([1, 2, 3], $this->effects());
    }

    /** PostgreSQL slows down when a transaction piles up savepoints. */
    public function testNoSavepointIsLeftInATransactionOfTheUser(): void
    {
        $this->begin();
        foreach ([[true, null], [true, static fn() => null], [false, null]] as $i => [$won, $write]) {
            $this->connection()->close(static fn(): bool => $won, $write);
            $last = new \ReflectionProperty(SqlConnection::class, 'savepoints')->getValue();
            self::assertIsInt($last);
            $this->db->exec('SAVEPOINT of_the_user');
            try {
                $this->db->exec("ROLLBACK TO SAVEPOINT sole_claim_$last");
                self::fail("A savepoint was left in case $i.");
            } catch (\PDOException) {
                $this->db->exec('ROLLBACK TO SAVEPOINT of_the_user');
            }
        }
        $this->rollBack();
        self::assertFalse($this->db->inTransaction());
    }

    public function testInsideATransactionOfTheUserAFailureOnlyUndoesTheClose(): void
    {
        $this->begin();
        $this->effect(1);
        try {
            $this->connection()->close($this->guard(2), static fn() => throw new \RuntimeException('boom'));
            self::fail('It must throw.');
        } catch (\RuntimeException) {
        }
        $this->commit();

        self::assertSame([1], $this->effects());
    }

    public function testACloseInsideTheWritesOfAnotherOneKeepsItsOwnSavepoint(): void
    {
        $db = $this->connection();

        $db->close($this->guard(1), function () use ($db): void {
            try {
                $db->close($this->guard(2), static fn() => throw new \RuntimeException('boom'));
            } catch (\RuntimeException) {
            }
            $db->close($this->guard(3), null);
        });

        self::assertSame([1, 3], $this->effects());
    }

    public function testAFailureAfterACloseInsideItUndoesBoth(): void
    {
        $db = $this->connection();
        $this->begin();
        try {
            $db->close($this->guard(1), function () use ($db): never {
                $db->close($this->guard(2), fn() => $this->effect(3));
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->commit();

        self::assertSame([], $this->effects());
    }

    public function testTwoObjectsMayShareThePdo(): void
    {
        [$one, $another] = [$this->connection(), $this->connection()];

        self::assertTrue($one->close($this->guard(1), function () use ($another): void {
            self::assertTrue($another->close($this->guard(2), fn() => $this->effect(3)));
        }));

        self::assertSame([1, 2, 3], $this->effects());
    }

    public function testAFailureAfterACloseOfAnotherObjectUndoesBoth(): void
    {
        [$one, $another] = [$this->connection(), $this->connection()];
        $this->begin();
        $this->effect(1);
        try {
            $one->close($this->guard(2), function () use ($another): never {
                $another->close($this->guard(3), fn() => $this->effect(4));
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->commit();

        self::assertSame([1], $this->effects());
    }

    /** What the user catches and commits must never include half of the writes. */
    public function testIfTheCloseCannotBeUndoneAloneTheWholeTransactionGoes(): void
    {
        $boom = new \RuntimeException('boom');
        $this->begin();
        $this->effect(1);
        $this->db->exec('SAVEPOINT of_the_user');
        try {
            $this->connection()->close($this->guard(2), function () use ($boom): never {
                $this->db->exec('ROLLBACK TO SAVEPOINT of_the_user'); // and the savepoint of the close goes with it
                $this->effect(3);
                throw $boom;
            });
        } catch (\RuntimeException $e) {
            self::assertSame($boom, $e);
        }

        self::assertFalse($this->db->inTransaction(), 'a commit of the user must complain');
        self::assertSame([], $this->effects());
    }

    public function testWritesThatSilenceTheErrorsAreRejected(): void
    {
        try {
            $this->connection()->close($this->guard(1), function (): void {
                $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
                $this->db->exec("INSERT INTO {$this->table}_effects (id) VALUES (1)");
            });
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('PDO must throw its errors', $e->getMessage());
        }

        self::assertSame(\PDO::ERRMODE_EXCEPTION, $this->db->getAttribute(\PDO::ATTR_ERRMODE));
        self::assertSame([], $this->effects());
    }

    public function testWritesThatSwallowADeadlockAreNeverReportedAsSaved(): void
    {
        $this->prepareDeadlock();
        try {
            $this->connection()->close($this->guard(1), function (): void {
                try {
                    $this->sufferDeadlock();
                } catch (\PDOException $e) {
                    self::assertTrue(EngineError::isRetryable($e), $e->getMessage());
                }
            });
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('must rethrow', $e->getMessage());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
        $this->clearDeadlock();
        self::assertSame([], $this->effects());
        self::assertFalse($this->db->inTransaction());
    }

    /** PostgreSQL aborts the whole transaction; MySQL only undoes the statement, and the rest is good. */
    public function testWritesThatSwallowADuplicateSaveEverythingOrNothing(): void
    {
        $this->effect(7);
        $closed = null;
        try {
            $closed = $this->connection()->close($this->guard(1), function (): void {
                try {
                    $this->effect(7);
                } catch (\PDOException) {
                }
            });
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('must rethrow', $e->getMessage());
        }

        self::assertSame(static::onMySql() ? [true, [1, 7]] : [null, [7]], [$closed, $this->effects()]);
        self::assertFalse($this->db->inTransaction());
    }

    public function testADeadlockInTheWritesArrivesAsTheEngineGaveIt(): void
    {
        $this->prepareDeadlock();
        try {
            $this->connection()->close($this->guard(1), $this->sufferDeadlock(...));
            self::fail('It must throw.');
        } catch (\PDOException $e) {
            self::assertTrue(EngineError::isRetryable($e), $e->getMessage());
        }
        $this->clearDeadlock();
        self::assertSame([], $this->effects());
    }

    public function testTheWritesAreNeverRepeated(): void
    {
        $writes = new \ArrayObject();
        try {
            $this->connection()->close($this->guard(1), static function () use ($writes): never {
                $writes->append(1);
                throw self::serializationFailure();
            });
        } catch (\PDOException) {
        }

        self::assertCount(1, $writes);
        self::assertSame([], $this->effects());
    }

    public function testATransactionTheEngineAlreadyUndidIsNotUsed(): void
    {
        $this->prepareDeadlock();
        $this->begin();
        try {
            $this->sufferDeadlock();
        } catch (\PDOException) {
            // The user forgets that their transaction is gone and goes on with the next unit.
        }
        try {
            $this->connection()->close($this->guard(1), null);
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('already rolled back', $e->getMessage());
        }
        $this->clearDeadlock();
        self::assertSame([], $this->effects());
    }

    public function testWritesThatCommitAreRejected(): void
    {
        foreach ([[1, static fn(\PDO $db): bool => $db->commit()], [2, static fn(\PDO $db): bool => $db->commit() && $db->beginTransaction()]] as [$id, $commit]) {
            try {
                $this->connection()->close($this->guard($id), fn(): bool => $commit($this->db));
                self::fail('It must throw.');
            } catch (InvalidUsage $e) {
                self::assertStringContainsString('ended the transaction', $e->getMessage());
            }
            self::assertFalse($this->db->inTransaction());
        }
    }

    public function testOnlyTheGuardIsRepeatedAfterASerializationFailure(): void
    {
        $guards = $writes = 0;

        self::assertTrue($this->connection()->close(function () use (&$guards): bool {
            $this->effect(1);
            if (++$guards < 3) {
                throw self::serializationFailure();
            }

            return true;
        }, static function () use (&$writes): void {
            $writes++;
        }));
        self::assertSame([3, 1, [1]], [$guards, $writes, $this->effects()]);
    }

    public function testTheGuardIsNotRepeatedForever(): void
    {
        $guards = 0;
        try {
            $this->connection()->close(static function () use (&$guards): never {
                $guards++;
                throw self::serializationFailure();
            }, null);
        } catch (\PDOException) {
        }

        self::assertSame(5, $guards);
    }

    public function testTheGuardIsNotRepeatedInsideATransactionOfTheUser(): void
    {
        $guards = 0;
        $this->begin();
        try {
            $this->connection()->close(static function () use (&$guards): never {
                $guards++;
                throw self::serializationFailure();
            }, null);
        } catch (\PDOException) {
        }

        self::assertSame(1, $guards);
    }

    // ---- own transactions

    public function testAnOwnTransactionIsReadCommittedWhateverTheSessionUses(): void
    {
        $this->db->exec(static::onMySql() ? 'SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE' : 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $sql = "SELECT COUNT(*) AS n FROM {$this->table}_effects";

        $seen = $this->connection()->ownTransaction('register', function () use ($sql): array {
            $before = $this->rows($sql);
            static::engine()->connect()->exec("INSERT INTO {$this->table}_effects (id, note) VALUES (1, 'x')");

            return [$before, $this->rows($sql)];
        });

        self::assertEquals([[['n' => 0]], [['n' => 1]]], $seen);
        self::assertFalse($this->db->inTransaction());
    }

    public function testAnOwnTransactionRefusesToRunInsideAnother(): void
    {
        $this->begin();

        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('register() was called inside an open transaction');
        $this->connection()->ownTransaction('register', static fn() => self::fail('It must not run.'));
    }

    public function testAnOwnTransactionIsRepeatedAfterADeadlockAndLeavesNothingBehind(): void
    {
        $tries = 0;

        self::assertSame(5, $this->connection()->ownTransaction('run', function () use (&$tries): int {
            $this->effect(++$tries);
            if ($tries < 5) {
                throw self::serializationFailure();
            }

            return $tries;
        }));
        self::assertSame([5], $this->effects());
    }

    public function testAnOwnTransactionGivesUpAfterFiveTriesAndNeverRepeatsOtherErrors(): void
    {
        foreach ([[self::serializationFailure(), 5], [new \RuntimeException('boom'), 1]] as [$error, $expected]) {
            $tries = new \ArrayObject();
            try {
                $this->connection()->ownTransaction('run', static function () use ($tries, $error): never {
                    $tries->append(1);
                    throw $error;
                });
            } catch (\RuntimeException $e) {
                self::assertSame($error, $e);
            }
            self::assertCount($expected, $tries);
            self::assertFalse($this->db->inTransaction());
        }
    }

    public function testItRollsBackWhatTheUserLeftOpen(): void
    {
        $db = $this->connection();
        self::assertFalse($db->abandonOpenTransaction());

        $this->begin();
        $this->effect(1);

        self::assertTrue($db->abandonOpenTransaction());
        self::assertSame([], $this->effects());
        self::assertFalse($this->db->inTransaction());
    }

    /** @return \Closure(): bool a guard that leaves a trace */
    protected function guard(int $id): \Closure
    {
        return function () use ($id): bool {
            $this->effect($id);

            return true;
        };
    }

    private static function serializationFailure(): \PDOException
    {
        $e = new \PDOException('simulated');
        $e->errorInfo = ['40001', 0, 'simulated'];

        return $e;
    }
}
