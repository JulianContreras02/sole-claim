<?php

declare(strict_types=1);

namespace SoleClaim\Dev;

use Infection\Mutator\Definition;
use Infection\Mutator\Mutator;
use Infection\Mutator\MutatorCategory;
use PhpParser\Node;
use PhpParser\Node\Scalar\String_;

/**
 * Breaks the SQL inside the string literals, which no standard mutator reads: drops each condition and each assignment, turns
 * comparisons around, and removes locks, orders and limits. If a test does not notice, that piece of SQL is not tested.
 *
 * A mutant must stay valid for the engine: one that fails to parse is "killed" by any test and proves nothing.
 *
 * @implements Mutator<String_>
 */
final class SqlMutator implements Mutator
{
    /** Each occurrence is replaced on its own. */
    private const array SWAPS = [
        ' < ' => [' >= '],
        ' >= ' => [' < '],
        ' IS NULL' => [' IS NOT NULL'],
        ' IS NOT NULL' => [' IS NULL'],
        "'completed'" => ["'pending'"],
        "'pending'" => ["'completed'"],
        'THEN 0 ELSE 1' => ['THEN 1 ELSE 0'],
        'THEN 1 ELSE 0' => ['THEN 0 ELSE 1'],
        'MIN(' => ['MAX('],
        'MAX(' => ['MIN('],
        'COUNT(*)' => ['MAX(1)'],
        '{now} + {lease}' => ['{now} - {lease}', '{now}'],
        'COALESCE(first_failed_at, {now})' => ['{now}'],
        'LEAST(times_claimed, 2147483646) + 1' => ['LEAST(times_claimed, 2147483646)', 'times_claimed + 1'],
        'ORDER BY times_claimed, id' => ['ORDER BY id', 'ORDER BY times_claimed, id DESC'],
        ' SKIP LOCKED' => [''],
        'FOR UPDATE SKIP LOCKED' => [''],
        'ORDER BY id FOR UPDATE' => ['ORDER BY id', 'FOR UPDATE'],
        'ORDER BY s.sort_key' => ['ORDER BY s.sort_key DESC'],
        ' LIMIT {limit}' => [''],
        'ON CONFLICT (workload, unit_key) DO NOTHING' => [''],
        'ON DUPLICATE KEY UPDATE workload = {table}.workload' => ['', 'ON DUPLICATE KEY UPDATE run_token = VALUES(run_token)'],
        'READ COMMITTED' => ['SERIALIZABLE'],
        ' {excluded}' => [''],
        "PATH '$[0]'" => ["PATH '$[1]'"],
        "PATH '$[1]'" => ["PATH '$[0]'"],
        '->> 0' => ['->> 1'],
        '->> 1' => ['->> 0'],
        '@@character_set_client' => ["'utf8mb4'"],
        '@@character_set_connection' => ["'utf8mb4'"],
        '@@character_set_results' => ["'utf8mb4'"],
        "current_setting('client_encoding')" => ["'UTF8'"],
        'j.n AS sort_key' => ['-j.n AS sort_key'],
    ];

    public static function getDefinition(): Definition
    {
        return new Definition('Breaks one piece of a SQL literal.', MutatorCategory::ORTHOGONAL_REPLACEMENT, null, "- WHERE id = ? AND run_token = ?\n+ WHERE id = ? AND (run_token = ? OR 1 = 1)");
    }

    public function getName(): string
    {
        return 'SqlMutator';
    }

    public function canMutate(Node $node): bool
    {
        return $node instanceof String_ && self::variants($node->value) !== [];
    }

    /** @return iterable<String_> */
    public function mutate(Node $node): iterable
    {
        foreach (self::variants($node->value) as $sql) {
            yield new String_($sql);
        }
    }

    public static function isSql(string $text): bool
    {
        return preg_match('/^\s*(SELECT|INSERT INTO|UPDATE|DELETE|SET)\s/', $text) === 1;
    }

    /** Mutants that change nothing: each group of units has one state, and only the open ones can be abandoned. */
    private const array EQUIVALENT = ['MIN(abandoned_for)'];

    /** @return list<string> */
    public static function variants(string $sql): array
    {
        if (! self::isSql($sql)) {
            return [];
        }
        $variants = [...self::withoutConditions($sql), ...self::withoutAssignments($sql)];
        foreach (self::SWAPS as $from => $replacements) {
            for ($at = strpos($sql, $from); $at !== false; $at = strpos($sql, $from, $at + 1)) {
                foreach ($replacements as $to) {
                    $variants[] = substr_replace($sql, $to, $at, strlen($from));
                }
            }
        }

        return array_values(array_filter(
            array_unique($variants),
            static fn(string $variant): bool => ! array_any(self::EQUIVALENT, static fn(string $piece): bool => str_contains($variant, $piece)),
        ));
    }

    /** @return list<string> */
    private static function withoutConditions(string $sql): array
    {
        $variants = [];
        preg_match_all('/\b(?:WHERE|JOIN \S+ \w+ ON)\s+/', $sql, $clauses, PREG_OFFSET_CAPTURE);
        foreach ($clauses[0] as [$keyword, $offset]) {
            $start = $offset + strlen($keyword);
            $conditions = self::split($sql, $start, '/\G\s+AND\s+/', '/\G\s+(?:WHERE|GROUP BY|ORDER BY|LIMIT|FOR UPDATE)\b|\G\s*\{excluded\}|\G\)/');
            foreach ($conditions as [$condition, $at]) {
                $variants[] = substr_replace($sql, self::always($condition), $at, strlen($condition));
                if (preg_match('/^\((.+) OR (.+)\)$/s', $condition, $sides) === 1) {
                    $variants[] = substr_replace($sql, $sides[1], $at, strlen($condition));
                    $variants[] = substr_replace($sql, $sides[2], $at, strlen($condition));
                }
            }
        }

        return $variants;
    }

    /** @return list<string> */
    private static function withoutAssignments(string $sql): array
    {
        if (preg_match('/^\s*UPDATE \S+ SET\s+/', $sql, $match) !== 1) {
            return [];
        }
        $variants = [];
        foreach (self::split($sql, strlen($match[0]), '/\G,\s*/', '/\G\s+WHERE\b/') as [$assignment, $at]) {
            $column = explode(' ', $assignment)[0];
            $variants[] = substr_replace($sql, str_contains($assignment, '?') ? "$column = LEFT(?, 0)" : "$column = $column", $at, strlen($assignment));
        }

        return $variants;
    }

    /**
     * The pieces between $separator, outside parentheses, until $end.
     *
     * @return list<array{string, int}> each with its position
     */
    private static function split(string $sql, int $start, string $separator, string $end): array
    {
        $pieces = [];
        $depth = 0;
        $at = $from = $start;
        for (; $at < strlen($sql); $at++) {
            if ($depth === 0 && preg_match($end, $sql, $match, 0, $at) === 1) {
                break;
            }
            if ($depth === 0 && preg_match($separator, $sql, $match, 0, $at) === 1) {
                $pieces[] = [substr($sql, $from, $at - $from), $from];
                $from = $at + strlen($match[0]);
                $at = $from - 1;

                continue;
            }
            $depth += match ($sql[$at]) {
                '(' => 1, ')' => -1, default => 0
            };
        }
        $pieces[] = [substr($sql, $from, $at - $from), $from];

        return $pieces;
    }

    /** Always true, and with the same parameters. */
    private static function always(string $condition): string
    {
        return "($condition OR 1 = 1)";
    }
}
