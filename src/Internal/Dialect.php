<?php

declare(strict_types=1);

namespace SoleClaim\Internal;

/**
 * @internal What changes from one engine to the other inside a statement.
 *
 * Statements are written whole, as literals, with marks such as {table} and {now}: that is what the SQL mutator reads.
 */
final readonly class Dialect
{
    public bool $mysql;

    public function __construct(Platform $platform, private string $table)
    {
        $this->mysql = $platform === Platform::MySql;
    }

    /**
     * What replaces a mark is not searched for more marks: it may be the user's own SQL.
     *
     * @param array<string, string> $marks
     */
    public function sql(string $template, array $marks = []): string
    {
        return strtr($template, $marks + [
            '{table}' => $this->table,
            // Of the engine, never of PHP, and of this statement, not of the start of the transaction.
            '{now}' => $this->mysql ? 'UTC_TIMESTAMP(6)' : 'statement_timestamp()',
        ]);
    }

    public function seconds(int $seconds): string
    {
        return $this->mysql ? "INTERVAL $seconds SECOND" : "interval '$seconds seconds'";
    }

    /** Whole seconds from the moment that $expression gives, which may use the usual marks. */
    public function secondsSince(string $expression): string
    {
        return $this->sql($this->mysql ? "TIMESTAMPDIFF(SECOND, $expression, {now})" : "CAST(FLOOR(EXTRACT(EPOCH FROM {now} - $expression)) AS bigint)");
    }

    /** An expression as text, compared byte by byte. */
    public function text(string $expression): string
    {
        return $this->mysql ? "CONVERT($expression USING utf8mb4) COLLATE utf8mb4_0900_bin" : "($expression)::text COLLATE \"C\"";
    }

    public static function list(int $count, string $item = '?'): string
    {
        return implode(', ', array_fill(0, $count, $item));
    }
}
