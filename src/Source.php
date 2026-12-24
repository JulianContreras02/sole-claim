<?php

declare(strict_types=1);

namespace SoleClaim;

/** Where the units come from: a query on the same database, or anything PHP can iterate. */
final readonly class Source
{
    /**
     * @param list<scalar|null>                             $params
     * @param iterable<int|string|null, int|string|null>|null $pairs
     */
    private function __construct(
        /** @internal */
        public ?string $sql,
        /** @internal */
        public array $params,
        /** @internal */
        public ?iterable $pairs,
    ) {}

    /**
     * A SELECT on the database of the control table. It must return three columns:
     *
     *  - unit_key:      identity of the unit, 1 to 255 characters. Compose it in SQL: CONCAT(event_id, ':', endpoint_id)
     *  - partition_key: what you will pass to run(), 1 to 255 characters. Use a constant if there is only one
     *  - sort_key:      order in which new units are registered, and so first claimed
     *
     * Filter by something that shrinks as time passes, such as a date: every row it returns costs an index lookup, also
     * when there is nothing new. Do not add a LIMIT; use the $limit of register().
     *
     * @param string            $sql    with positional "?" placeholders only
     * @param list<scalar|null> $params
     *
     * @throws InvalidUsage
     */
    public static function query(string $sql, array $params = []): self
    {
        $sql = rtrim($sql, "; \n\r\t\v\0");
        if ($sql === '') {
            throw InvalidUsage::emptySource();
        }
        if (! self::isList($params)) {
            throw InvalidUsage::namedPlaceholders();
        }

        return new self($sql, $params, null);
    }

    /**
     * Pairs of unit key => partition key, from an array or a generator:
     *
     *     foreach ($bucket->list() as $file) {
     *         yield "{$file->path}@{$file->version}" => $file->supplier;
     *     }
     *
     * Every pair is sent to the database each time, registered or not: list only what can still be new. A generator can
     * be consumed once, so build a new Source for each register().
     *
     * @param iterable<int|string|null, int|string|null> $partitionByUnit
     *
     * @throws InvalidUsage a plain list, whose keys 0, 1, 2… would become the units
     */
    public static function iterable(iterable $partitionByUnit): self
    {
        if (is_array($partitionByUnit) && $partitionByUnit !== [] && array_is_list($partitionByUnit)) {
            throw InvalidUsage::listInsteadOfPairs();
        }

        return new self(null, [], $partitionByUnit);
    }

    /**
     * PHP does not enforce the list<scalar|null> of the documentation.
     *
     * @param array<mixed> $values
     */
    private static function isList(array $values): bool
    {
        return array_is_list($values);
    }
}
