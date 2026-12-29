<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the documents say about the repository must stay true when the repository changes. */
final class DocumentationTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../';

    /** @return iterable<string, array{string}> */
    public static function documents(): iterable
    {
        foreach (['*.md', 'docs/*.md', 'docs/*/*.md', 'experiments/*/*.md'] as $pattern) {
            foreach (self::files($pattern) as $file) {
                $name = substr($file, strlen(self::ROOT));

                yield $name => [$name];
            }
        }
    }

    /** A link to a line carries the name of its test as its title: [killed](tests/X.php#L51 "testAfterASigkill"). */
    #[DataProvider('documents')]
    public function testEveryLinkInsideTheRepositoryLeadsWhereItSays(string $document): void
    {
        $broken = [];

        foreach (self::links(self::read($document)) as [$link, $path, $anchor, $title]) {
            $file = $path === '' ? $document : ltrim(dirname($document) . '/' . $path, './');

            if (!file_exists(self::ROOT . $file)) {
                $broken[] = "$link: there is no $file";
            } elseif (preg_match('/^L(\d+)$/', $anchor, $line) === 1) {
                $text = explode("\n", self::read($file))[(int) $line[1] - 1] ?? '';

                if ($title === '' || !str_contains($text, "function $title(")) {
                    $broken[] = "$link: that line is «" . trim($text) . '»';
                }
            } elseif ($anchor !== '' && !in_array($anchor, self::anchors(self::read($file)), true)) {
                $broken[] = "$link: $file has no such heading";
            }
        }

        self::assertSame([], $broken);
    }

    /** Both languages promise the same: the same rows, with the same proofs, in the same order. */
    public function testBothReadmesHaveTheSameTables(): void
    {
        $english = self::tables(self::read('README.md'));

        self::assertNotSame([], $english);
        self::assertSame($english, self::tables(self::read('README.es.md')));
    }

    public function testEveryGuaranteeHasAProof(): void
    {
        $rows = self::rowsUnder('## What it guarantees', self::read('README.md'));
        self::assertGreaterThan(8, count($rows));

        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/\(tests\/\S+#L\d+ "test\w+"\)/', $row);
        }
    }

    public function testTheLimitsComeRightAfterTheGuarantees(): void
    {
        preg_match_all('/^## .*/m', self::read('README.md'), $headings);
        $position = array_search('## What it guarantees', $headings[0], true);

        self::assertIsInt($position);
        self::assertSame('## What it does not guarantee', $headings[0][$position + 1] ?? null);
        self::assertGreaterThan(8, count(self::rowsUnder('## What it does not guarantee', self::read('README.md'))));
    }

    /** Nobody can promise it for a call to another system, and it is the first thing that a reader would hold against us. */
    #[DataProvider('documents')]
    public function testNothingIsPromisedExactlyOnce(string $document): void
    {
        self::assertDoesNotMatchRegularExpression('/exactly[\s-]once|exactamente una vez/i', self::read($document));
    }

    public function testTheVersionsAreTheOnesTheCiRuns(): void
    {
        $ci = self::read('.github/workflows/ci.yml');
        self::assertSame(1, preg_match('/^ +php: \[(.+)\]\n +engine: \[(.+)\]$/m', $ci, $matrix));
        $versions = static function (string $list, string $name): string {
            preg_match_all("/'$name([\d.]+)'/", $list, $found);

            return implode(', ', $found[1]);
        };

        foreach (['README.md', 'README.es.md'] as $readme) {
            $text = self::read($readme);
            self::assertStringContainsString('| PHP | ' . $versions($matrix[1], '') . ' |', $text);
            self::assertStringContainsString('| MySQL | ' . $versions($matrix[2], 'mysql ') . ' |', $text);
            self::assertStringContainsString('| PostgreSQL | ' . $versions($matrix[2], 'pgsql ') . ' |', $text);
        }
    }

    /** At least two rejected alternatives in each decision, or it was not a decision. */
    public function testEveryDecisionSaysWhatWasRejected(): void
    {
        $decisions = self::files('docs/decisions/0*.md');
        self::assertGreaterThanOrEqual(6, count($decisions));
        $index = self::read('docs/decisions/README.md');

        foreach ($decisions as $file) {
            $text = (string) file_get_contents($file);
            self::assertSame(1, preg_match('/^## Rejected\n\n((?:- .+\n?)+)/m', $text, $rejected), $file);
            self::assertGreaterThanOrEqual(2, substr_count("\n" . $rejected[1], "\n- "), $file);
            self::assertStringContainsString('(' . basename($file) . ')', $index);
        }
    }

    /** @return list<string> */
    private static function files(string $pattern): array
    {
        $files = glob(self::ROOT . $pattern);

        return $files === false ? [] : $files;
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . $file);
    }

    /** @return list<array{string, string, string, string}> the link, its path, what follows the # and its title */
    private static function links(string $text): array
    {
        $text = (string) preg_replace('/^```.*?^```$/ms', '', $text);
        preg_match_all('/\]\((?!\w+:)([^\s)#]*)(?:#([^\s)]+))?(?: "([^"]+)")?\)/', $text, $links, PREG_SET_ORDER);

        return array_map(static fn(array $link): array => [$link[0], $link[1], $link[2] ?? '', $link[3] ?? ''], $links);
    }

    /** @return list<string> as GitHub makes them */
    private static function anchors(string $text): array
    {
        preg_match_all('/^#+ (.+)$/m', $text, $headings);

        return array_map(static fn(string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($heading))), $headings[1]);
    }

    /** @return list<list<list<string>>> of each table, the links and the code of every row: what does not depend on the language */
    private static function tables(string $text): array
    {
        preg_match_all('/(?:^\|.*\n)+/m', $text, $tables);

        return array_map(static function (string $table): array {
            return array_map(static function (string $row): array {
                preg_match_all('/`[^`]+`|\]\([^)]+\)/', str_replace('docs/README.es.md', 'docs/README.md', $row), $found);

                return $found[0];
            }, array_slice(explode("\n", trim($table)), 2));
        }, $tables[0]);
    }

    /** @return list<string> */
    private static function rowsUnder(string $heading, string $text): array
    {
        $section = explode("\n## ", explode("$heading\n", $text)[1] ?? '')[0];
        preg_match_all('/^\|.*$/m', $section, $rows);

        return array_slice($rows[0], 2);
    }
}
