<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Contract;

use SoleClaim\Internal\PdoConnection;
use SoleClaim\InvalidRow;
use SoleClaim\InvalidUsage;
use SoleClaim\Registration;
use SoleClaim\RunResult;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Support\Background;
use SoleClaim\Tests\Support\RecordingConnection;
use SoleClaim\Tests\Support\StoreTestCase;
use SoleClaim\Workload;

abstract class RegisterContract extends StoreTestCase
{
    public function testAUnitIsRegisteredOnceForGood(): void
    {
        $source = $this->literal([['a', 'p1'], ['b', 'p2']]);

        self::assertSame(2, $this->soleClaim->register($this->work, $source)->registered);
        self::assertSame(0, $this->soleClaim->register($this->work, $source)->registered);
        self::assertSame(1, $this->soleClaim->register($this->work, $this->literal([['b', 'other'], ['c', 'p3']]))->registered);
        self::assertSame(['a' => 'p1', 'b' => 'p2', 'c' => 'p3'], $this->stored());
    }

    public function testEachWorkloadHasItsOwnUnits(): void
    {
        $other = new Workload('W', chunkSize: 10, worstChunkSeconds: 10, leaseSeconds: 60);

        self::assertSame(1, $this->soleClaim->register($this->work, $this->literal([['a', 'p']]))->registered);
        self::assertSame(1, $this->soleClaim->register($other, $this->literal([['a', 'p']]))->registered);
    }

    public function testANewUnitIsWaitingAndHasNoHistory(): void
    {
        (void) $this->soleClaim->register($this->work, $this->literal([['a', 'p']]));

        self::assertEquals(
            [['state' => 'pending', 'times_claimed' => 0, 'leased_until' => null, 'outcome' => null, 'first_failed_at' => null, 'age' => 0]],
            $this->rows('SELECT state, times_claimed, leased_until, outcome, first_failed_at, ' . $this->age('registered_at') . " AS age FROM {$this->table}"),
        );
    }

    public function testKeysThatOnlyLookAlikeAreDifferentUnits(): void
    {
        $keys = ['a', 'A', 'á', 'a ', ' a', '日本', '中国', '😀', '"\\', "a\nb", '0', '00', '1e3', "x' OR 1=1 --"];
        $pairs = array_map(static fn(string $key): array => [$key, $key], $keys);

        self::assertSame(count($keys), $this->soleClaim->register($this->work, $this->literal($pairs))->registered);
        self::assertEqualsCanonicalizing($keys, array_column($this->rows("SELECT partition_key FROM {$this->table}"), 'partition_key'));

        $iterated = $this->soleClaim->register($this->work, Source::iterable((static function () use ($keys): iterable {
            foreach ($keys as $key) {
                yield $key => $key;
            }
        })()));
        self::assertSame([0, []], [$iterated->registered, $iterated->invalid], 'an iterable names the same units');
    }

    public function testInvalidRowsComeBackWithTheirReasonAndDoNotStopTheOthers(): void
    {
        $long = str_repeat(self::LONG, 256);
        $fits = str_repeat(self::LONG, 255);
        $rows = [[null, 'p'], ['', 'p'], [$long, 'p'], ['no partition', null], ['empty partition', ''], ['long partition', $long], [$fits, $fits]];
        $expected = [
            ['long partition', $long, 'partition_key is longer than 255 characters'],
            [$long, 'p', 'unit_key is longer than 255 characters'],
            [null, 'p', 'unit_key is null'],
            ['', 'p', 'unit_key is empty'],
            ['no partition', null, 'partition_key is null'],
            ['empty partition', '', 'partition_key is empty'],
        ];

        $queried = $this->soleClaim->register($this->work, $this->literal($rows));
        self::assertSame([1, false], [$queried->registered, $queried->moreInvalid]);
        self::assertEqualsCanonicalizing($expected, self::plain($queried->invalid));
        self::assertSame([$fits], array_column($this->rows("SELECT unit_key FROM {$this->table}"), 'unit_key'));

        $this->db->exec("DELETE FROM {$this->table}");
        $iterated = $this->soleClaim->register($this->work, Source::iterable(self::pairs($rows)));
        self::assertSame(1, $iterated->registered);
        self::assertEqualsCanonicalizing($expected, self::plain($iterated->invalid), 'the rule is the same in SQL and in PHP');
    }

    public function testTextTheDatabaseCannotKeepIsInvalid(): void
    {
        $rows = [["nul\0byte", 'p'], ["\xC3", 'p'], ['ok', "\xC3"]];
        $source = static::onMySql()
            ? Source::query("SELECT 0x6E756C0062797465 AS unit_key, 'p' AS partition_key, 1 AS sort_key UNION ALL SELECT 0xC3, 'p', 2 UNION ALL SELECT 'ok', 0xC3, 3")
            : Source::iterable(self::pairs($rows)); // PostgreSQL cannot even hold them
        $registration = $this->soleClaim->register($this->work, $source);

        self::assertSame(0, $registration->registered);
        $binary = 'is not valid UTF-8 (convert binary values, such as a BINARY(16) UUID, to text)';
        self::assertEqualsCanonicalizing(
            [["nul\0byte", 'p', 'unit_key contains a NUL byte'], ["\xC3", 'p', "unit_key $binary"], ['ok', "\xC3", "partition_key $binary"]],
            self::plain($registration->invalid),
        );
    }

    public function testItReturnsUpToAHundredInvalidRowsAndSaysThatThereAreMore(): void
    {
        foreach ([[100, false], [101, true]] as [$count, $more]) {
            $rows = array_fill(0, $count, ['', 'p']);
            foreach ([$this->literal($rows), Source::iterable(self::pairs($rows))] as $source) {
                $registration = $this->soleClaim->register($this->work, $source);
                self::assertCount(100, $registration->invalid);
                self::assertSame($more, $registration->moreInvalid);
            }
        }
    }

    public function testTheLimitCountsNewUnitsAndNothingElse(): void
    {
        $rows = [['old', 'p'], ['', 'p'], [null, 'p'], ['a', 'first'], ['a', 'second'], ['a', 'third'], ['b', 'p'], ['c', 'p'], ['d', 'p']];
        (void) $this->soleClaim->register($this->work, $this->literal([['old', 'p']]));

        self::assertSame(2, $this->soleClaim->register($this->work, $this->literal($rows), limit: 2)->registered);
        self::assertSame(['old' => 'p', 'a' => 'first', 'b' => 'p'], $this->stored(), 'in the order of sort_key, and the first partition wins');
        self::assertSame(2, $this->soleClaim->register($this->work, $this->literal($rows), limit: 5)->registered);
    }

    public function testTheOrderOfAnIterableIsKept(): void
    {
        $pairs = self::pairs([['b', 'first'], ['a', 'first'], ['b', 'second'], ['c', 'first']]);

        self::assertSame(2, $this->soleClaim->register($this->work, Source::iterable($pairs), limit: 2)->registered);
        self::assertSame(['a' => 'first', 'b' => 'first'], $this->stored());
    }

    public function testItAsksOnlyForTheInvalidRowsItReturnsAndOneMore(): void
    {
        $connection = new RecordingConnection(new PdoConnection($this->db));

        (void) new SoleClaim($connection, $this->table)->register($this->work, $this->literal(array_fill(0, 150, ['', 'p'])));

        self::assertSame([101], array_column(array_filter($connection->selects, static fn(array $select): bool => str_contains($select[0], 'IS NOT TRUE')), 2));
    }

    public function testTheLimitOfAnIterableStopsReadingIt(): void
    {
        $read = new \ArrayObject();
        $endless = (static function () use ($read): iterable {
            while (true) {
                $read->append(1);
                yield 'u' . count($read) => 'p';
            }
        })();

        self::assertSame(1500, $this->soleClaim->register($this->work, Source::iterable($endless), limit: 1500)->registered);
        self::assertCount(2000, $read, 'it reads in batches of 1000');
        self::assertEquals([['n' => 1500]], $this->rows("SELECT COUNT(*) AS n FROM {$this->table}"));
    }

    public function testALimitThatRegistersNothingIsRejected(): void
    {
        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('limit must be 1 or more; 0 given');

        (void) $this->soleClaim->register($this->work, $this->literal([['a', 'p']]), limit: 0); // @phpstan-ignore argument.type (the mistake under test)
    }

    public function testASourceLargerThanARoundIsRegisteredWhole(): void
    {
        $digit = '(' . implode(' UNION ALL ', array_map(static fn(int $d): string => "SELECT $d AS d", range(0, 9))) . ')';
        $n = 'a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d';
        $source = Source::query("SELECT $n AS unit_key, 'p' AS partition_key, $n AS sort_key FROM $digit a, $digit b, $digit c, $digit e, $digit f WHERE $n <= ? -- the user's comment", [10_000]);

        self::assertSame(10_001, $this->soleClaim->register($this->work, $source)->registered);
        self::assertSame(0, $this->soleClaim->register($this->work, $source)->registered);
    }

    public function testAnIterableOfSeveralBatchesIsRegisteredWhole(): void
    {
        $pairs = array_fill_keys(range(1, 2001), 7);

        self::assertSame(2001, $this->soleClaim->register($this->work, Source::iterable($pairs))->registered);
        self::assertSame(0, $this->soleClaim->register($this->work, Source::iterable($pairs))->registered);
        self::assertSame(['7'], array_column($this->rows("SELECT DISTINCT partition_key FROM {$this->table}"), 'partition_key'));
    }

    public function testTheUsersQueryIsNotTouched(): void
    {
        $source = Source::query("SELECT '{now} {table} {limit}' AS unit_key, '{unit}' AS partition_key, 1 AS sort_key");

        self::assertSame(1, $this->soleClaim->register($this->work, $source)->registered);
        self::assertSame(['{now} {table} {limit}' => '{unit}'], $this->stored());
    }

    /** Two registrations that insert in the same order wait for each other. In different orders, they deadlock. */
    public function testUnitsAreInsertedInTheOrderOfTheUniqueIndex(): void
    {
        (void) $this->soleClaim->register($this->work, $this->literal([['b', 'p'], ['10', 'p'], ['a', 'p'], ['9', 'p'], ['B', 'p']]));

        self::assertSame(['10', '9', 'B', 'a', 'b'], array_column($this->rows("SELECT unit_key FROM {$this->table} ORDER BY id"), 'unit_key'));
    }

    public function testTheEncodingIsCheckedOnlyOnce(): void
    {
        $connection = new RecordingConnection(new PdoConnection($this->db));
        $soleClaim = new SoleClaim($connection, $this->table);
        $soleClaim->claimable($this->work);
        $soleClaim->claimable($this->work);

        self::assertCount(3, $connection->selects);
    }

    public function testLosingEveryRoundToAQuickerProcessIsNotAnError(): void
    {
        $quicker = $this->on(static::engine()->connect());
        $connection = new RecordingConnection(new PdoConnection($this->db), function (string $sql) use ($quicker): void {
            if (str_contains($sql, 'ORDER BY s.sort_key') && count($this->stored()) < 2) {
                (void) $quicker->register($this->work, Source::iterable(['a' => 'theirs', 'b' => 'theirs']), limit: 1);
            }
        });

        $registration = new SoleClaim($connection, $this->table)->register($this->work, $this->literal([['a', 'mine'], ['b', 'mine'], ['c', 'mine']]), limit: 1);

        self::assertSame(1, $registration->registered);
        self::assertSame(['a' => 'theirs', 'b' => 'theirs', 'c' => 'mine'], $this->stored());
    }

    public function testAnEmptySourceIsFine(): void
    {
        self::assertSame(0, $this->soleClaim->register($this->work, Source::iterable([]))->registered);
        self::assertSame(0, $this->soleClaim->register($this->work, Source::query('SELECT 1 AS unit_key, 1 AS partition_key, 1 AS sort_key WHERE 1 = 0'))->registered);
    }

    public function testAMissingColumnIsNamed(): void
    {
        foreach (['unit_key', 'partition_key', 'sort_key'] as $missing) {
            $columns = array_diff(['unit_key', 'partition_key', 'sort_key'], [$missing]);
            try {
                (void) $this->soleClaim->register($this->work, Source::query('SELECT ' . implode(', ', array_map(static fn(string $c): string => "1 AS $c", $columns))));
                self::fail("$missing is missing");
            } catch (InvalidUsage $e) {
                self::assertStringContainsString('must return the columns unit_key, partition_key and sort_key', $e->getMessage());
                self::assertInstanceOf(\PDOException::class, $e->getPrevious());
            }
        }
    }

    public function testAMistakeInTheUsersOwnQueryArrivesAsTheEngineGaveIt(): void
    {
        $this->expectException(\PDOException::class);

        (void) $this->soleClaim->register($this->work, Source::query("SELECT oops AS unit_key, 1 AS partition_key, 1 AS sort_key FROM {$this->table}_effects"));
    }

    public function testItRefusesToRunInsideATransaction(): void
    {
        $this->db->beginTransaction();

        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('register() was called inside an open transaction');
        (void) $this->soleClaim->register($this->work, $this->literal([['a', 'p']]));
    }

    public function testAConnectionThatWouldMixUpKeysIsRejected(): void
    {
        $settings = static::onMySql()
            ? ["SET character_set_client = 'latin1'", "SET character_set_connection = 'latin1'", "SET character_set_results = 'latin1'"]
            : ["SET client_encoding = 'LATIN1'"];
        foreach ($settings as $setting) {
            $db = static::engine()->connect();
            $db->exec($setting);
            foreach ([
                static fn(SoleClaim $soleClaim, Workload $work): Registration => $soleClaim->register($work, Source::iterable(['日本' => 'p', '中国' => 'p'])),
                static fn(SoleClaim $soleClaim, Workload $work): RunResult => $soleClaim->run($work, 'p', 1, static fn() => null),
                static fn(SoleClaim $soleClaim, Workload $work): array => $soleClaim->claimable($work),
                static fn(SoleClaim $soleClaim, Workload $work): array => $soleClaim->status($work),
            ] as $operation) {
                try {
                    $operation($this->on($db), $this->work);
                    self::fail($setting);
                } catch (InvalidUsage $e) {
                    self::assertMatchesRegularExpression('/must use UTF-8, and it uses "[^"]*latin1/i', $e->getMessage());
                }
            }
        }
    }

    public function testAUnitThatAnotherProcessRegistersMeanwhileIsNotCounted(): void
    {
        $rival = Background::run(function (\Closure $ready): void {
            $db = static::engine()->connect();
            $db->beginTransaction();
            $db->exec("INSERT INTO {$this->table} (workload, unit_key, partition_key, registered_at, last_transition_at) VALUES ('w', 'b', 'theirs', now(), now())");
            $ready();
            usleep(200_000); // by then the other side has seen that "b" is new, and waits to insert it
            $db->commit();
        });
        // With this option MySQL counts as affected the rows that were already there.
        $db = static::engine()->connect(static::onMySql() ? [\Pdo\Mysql::ATTR_FOUND_ROWS => true] : []);
        $registration = $this->on($db)->register($this->work, Source::iterable(['a' => 'mine', 'b' => 'mine', 'c' => 'mine']));
        $rival->wait();

        self::assertSame(2, $registration->registered);
        self::assertEqualsCanonicalizing(['a' => 'mine', 'b' => 'theirs', 'c' => 'mine'], $this->stored());
    }

    /** @param list<InvalidRow> $rows
     *  @return list<array{string|null, string|null, string}> */
    private static function plain(array $rows): array
    {
        return array_map(static fn(InvalidRow $row): array => [$row->unitKey, $row->partitionKey, $row->reason], $rows);
    }

    /** @param list<array{string|null, string|null}> $rows
     *  @return iterable<string|null, string|null> */
    private static function pairs(array $rows): iterable
    {
        foreach ($rows as [$unit, $partition]) {
            yield $unit => $partition;
        }
    }

    private function age(string $column): string
    {
        return static::onMySql() ? "TIMESTAMPDIFF(SECOND, $column, UTC_TIMESTAMP(6))" : "CAST(FLOOR(EXTRACT(EPOCH FROM now() - $column)) AS int)";
    }
}
