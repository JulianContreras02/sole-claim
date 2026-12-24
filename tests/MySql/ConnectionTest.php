<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use Pdo\Mysql;
use SoleClaim\InvalidUsage;
use SoleClaim\Tests\Contract\ConnectionContract;
use SoleClaim\Tests\Support\Engine;

/** Without a buffer, MySQL refuses every statement, also a rollback, until the last row of the previous one is read. */
final class ConnectionTest extends ConnectionContract
{
    private ?\PDOStatement $halfRead = null;

    protected static function engine(): Engine
    {
        return Engine::MySql;
    }

    public function testAHalfReadResultDoesNotPreventUndoing(): void
    {
        $this->db->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
        foreach ([true, false] as $joined) {
            if ($joined) {
                $this->db->beginTransaction();
            }
            try {
                $this->connection()->close($this->guard(1), $this->failHalfRead(...));
                self::fail('It must throw.');
            } catch (\RuntimeException $e) {
                self::assertSame('boom', $e->getMessage());
            }
            $this->release();
            self::assertSame($joined, $this->db->inTransaction());
            if ($joined) {
                $this->db->commit();
            }
            self::assertSame([], $this->effects());
            self::assertEquals(false, $this->db->getAttribute(Mysql::ATTR_USE_BUFFERED_QUERY), 'the option of the user comes back');
        }
    }

    public function testIfNothingCanBeUndoneItSaysNotToCommit(): void
    {
        try {
            $this->connection()->close($this->guard(1), function (): void {
                $this->db->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
                $this->failHalfRead();
            });
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('Do not commit', $e->getMessage());
            self::assertSame('boom', $e->getPrevious()?->getMessage());
        }
        $this->release();
        self::assertTrue($this->connection()->abandonOpenTransaction());
        self::assertSame([], $this->effects());
    }

    public function testACloseThatCannotStartLeavesTheTransactionOfTheUserAlone(): void
    {
        $this->db->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
        $this->db->beginTransaction();
        $this->effect(1);
        $this->readHalf();
        try {
            $this->connection()->close($this->guard(2), null);
            self::fail('It must throw.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('2014', $e->getMessage());
        }
        $this->release();
        $this->db->commit();

        self::assertSame([1], $this->effects());
    }

    private function failHalfRead(): never
    {
        $this->effect(2);
        $this->readHalf();

        throw new \RuntimeException('boom');
    }

    private function release(): void
    {
        $this->halfRead?->closeCursor();
        $this->halfRead = null;
    }

    private function readHalf(): void
    {
        $statement = $this->db->query('SELECT 1 UNION SELECT 2 UNION SELECT 3');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $statement->fetch();
        $this->halfRead = $statement;
    }
}
