<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use SoleClaim\Dev\SqlMutator;

/** The mutation tests promise that every SQL statement is attacked. This is what makes that promise true for the next one. */
final class SqlMutatorTest extends TestCase
{
    /** Statements that only change how fast something is, or that have no part to break. */
    private const array WITHOUT_EFFECT = ['SET LOCAL jit = off', 'SELECT 1', 'SELECT pg_current_xact_id()'];

    public function testEveryStatementOfTheLibraryHasMutants(): void
    {
        $statements = 0;
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $nodes = new ParserFactory()->createForHostVersion()->parse((string) file_get_contents($file->getPathname())) ?? [];
            foreach (new NodeFinder()->findInstanceOf($nodes, String_::class) as $literal) {
                if (SqlMutator::isSql($literal->value) && ! in_array($literal->value, self::WITHOUT_EFFECT, true)) {
                    $statements++;
                    self::assertNotSame([], SqlMutator::variants($literal->value), "No mutant for: $literal->value");
                }
            }
        }

        self::assertGreaterThan(10, $statements);
    }

    public function testItBreaksOnePieceAtATimeAndKeepsTheParameters(): void
    {
        $sql = "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE id = ? AND (a IS NULL OR a < {now}) {excluded}";

        self::assertSame([
            "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE (id = ? OR 1 = 1) AND (a IS NULL OR a < {now}) {excluded}",
            "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE id = ? AND ((a IS NULL OR a < {now}) OR 1 = 1) {excluded}",
            "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE id = ? AND a IS NULL {excluded}",
            "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE id = ? AND a < {now} {excluded}",
            "UPDATE {table} SET outcome = LEFT(?, 0), leased_until = NULL WHERE id = ? AND (a IS NULL OR a < {now}) {excluded}",
            "UPDATE {table} SET outcome = ?, leased_until = leased_until WHERE id = ? AND (a IS NULL OR a < {now}) {excluded}",
            "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE id = ? AND (a IS NULL OR a >= {now}) {excluded}",
            "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE id = ? AND (a IS NOT NULL OR a < {now}) {excluded}",
            "UPDATE {table} SET outcome = ?, leased_until = NULL WHERE id = ? AND (a IS NULL OR a < {now})",
        ], SqlMutator::variants($sql));
    }
}
