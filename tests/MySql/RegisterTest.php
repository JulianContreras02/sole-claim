<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\InvalidUsage;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Contract\RegisterContract;
use SoleClaim\Tests\Support\Engine;

final class RegisterTest extends RegisterContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }

    /** The table was not created from our DDL: for its unique key "a" and "A" are the same, and for us they are not. */
    public function testATableThatMixesUpKeysIsReportedInsteadOfTryingForever(): void
    {
        $this->db->exec("CREATE TABLE {$this->table}_ci LIKE {$this->table}");
        $this->db->exec("ALTER TABLE {$this->table}_ci MODIFY unit_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL");
        $soleClaim = SoleClaim::usingPdo($this->db, "{$this->table}_ci");
        $source = Source::iterable(['a' => 'p', 'A' => 'p', 'b' => 'p']);
        try {
            self::assertSame(1, $soleClaim->register($this->work, $source, limit: 1)->registered);
            (void) $soleClaim->register($this->work, $source, limit: 1);
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('The unit "A" looks new but cannot be inserted', $e->getMessage());
        } finally {
            $this->db->exec("DROP TABLE {$this->table}_ci");
        }
    }
}
