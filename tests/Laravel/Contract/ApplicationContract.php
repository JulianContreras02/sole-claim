<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\Contract;

use App\Jobs\DeliverWebhooks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use SoleClaim\Event\UnitsStartedFailing;
use SoleClaim\InvalidUsage;
use SoleClaim\Laravel\SoleClaimServiceProvider;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Support\Engine;
use SoleClaim\Unit;
use SoleClaim\Workload;

/** The package inside an application: what it binds, what it publishes, and how the jobs that use it are tested. */
abstract class ApplicationContract extends TestCase
{
    private string $table;

    private string $published;

    /** @var array<string, true> */
    private static array $migrated = [];

    abstract protected static function engine(): Engine;

    protected function setUp(): void
    {
        $this->table = Engine::table();
        $this->published = sys_get_temp_dir() . '/sole-claim-' . bin2hex(random_bytes(6));
        $server = static::engine()->connect();
        if (! isset(self::$migrated[static::engine()->value])) {
            static::engine()->migrate($server);
            self::$migrated[static::engine()->value] = true;
        }
        $server->exec("DELETE FROM {$this->table}");
        $server->exec("DELETE FROM {$this->table}_effects");
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        new Filesystem()->deleteDirectory($this->published);
    }

    protected function getPackageProviders($app): array
    {
        return [SoleClaimServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app->useConfigPath("{$this->published}/config");
        $app->useDatabasePath("{$this->published}/database");
        $config = $app->make(Repository::class);
        $config->set('database.connections.main', static::engine()->config());
        $config->set('database.connections.other', static::engine()->config());
        $config->set('database.default', 'main');
        $config->set('logging.default', 'null');
        $config->set('sole-claim', ['table' => $this->table]);
    }

    // ---- what the container gives

    public function testAnInjectedSoleClaimWritesWithTheConnectionOfTheApplication(): void
    {
        $this->register('a');
        $result = $this->soleClaim()->run($this->work(), 'p', 60, function (array $units): void {
            self::assertTrue($units[0]->complete('done', function (): void {
                DB::transaction(fn() => $this->insertEffect(1));
                self::assertSame(1, DB::transactionLevel());
            }));
        });

        self::assertSame(1, $result->completed);
        self::assertSame([[1], ['a' => 'done']], [$this->effects(), $this->outcomes()]);
    }

    /** With a singleton, a change after the first use would send the outcome and the writes to different connections. */
    public function testEachInjectionReadsTheConfigurationOfTheMoment(): void
    {
        $this->register('a');
        self::assertCount(1, $this->soleClaim()->claimable($this->work()));

        config(['sole-claim.connection' => 'other']);
        DB::connection('other')->enableQueryLog();
        self::assertCount(1, $this->soleClaim()->claimable($this->work()));
        self::assertNotSame([], DB::connection('other')->getQueryLog());

        config(['sole-claim.table' => 'not_there']);
        $this->expectExceptionMessage('not_there');
        $this->soleClaim()->claimable($this->work());
    }

    /** Otherwise the transaction would start in one connection and end in another, and the first would stay open. */
    public function testTheSameObjectKeepsItsConnection(): void
    {
        $this->register('a');
        $soleClaim = $this->soleClaim();
        $result = $soleClaim->run($this->work(), 'p', 60, static function (array $units): void {
            self::assertTrue($units[0]->complete('done', static fn() => DB::setDefaultConnection('other')));
        });

        self::assertSame([1, 0], [$result->completed, DB::connection('main')->transactionLevel()]);
        self::assertSame(['a' => 'done'], $this->outcomes());
    }

    public function testTheSameObjectSurvivesAPurge(): void
    {
        $soleClaim = $this->soleClaim();
        self::assertSame([], $soleClaim->claimable($this->work()));
        DB::purge();

        self::assertSame(1, $soleClaim->register($this->work(), Source::iterable(['a' => 'p']))->registered);
    }

    public function testItUsesThePrefixOfTheConnectionLikeTheRestOfLaravel(): void
    {
        [$prefix, $rest] = [substr($this->table, 0, 5), substr($this->table, 5)];
        config(['database.connections.prefixed' => ['prefix' => $prefix] + static::engine()->config(), 'sole-claim.connection' => 'prefixed', 'sole-claim.table' => $rest]);
        $this->register('a');

        self::assertSame(1, DB::connection('prefixed')->table($rest)->count());
        self::assertSame(['a' => null], $this->outcomes());
        if (static::engine() === Engine::PgSql) {
            config(['sole-claim.table' => "public.$rest"]);
            self::assertCount(1, $this->soleClaim()->claimable($this->work()));
        }
    }

    public function testAnotherEngineIsRefusedByName(): void
    {
        config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);

        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('The "sqlite" driver is not supported');
        $this->soleClaim();
    }

    // ---- events and log

    public function testAListenerOfLaravelHearsTheEvents(): void
    {
        $heard = [];
        Event::listen(static function (UnitsStartedFailing $event) use (&$heard): void {
            $heard[] = [$event->workload, $event->partition, $event->unitKeys, $event->error];
        });
        $this->failOne();

        self::assertSame([['w', 'p', ['a'], 'boom']], $heard);
    }

    public function testEventFakeWorksAfterTheFirstUse(): void
    {
        $this->register('b');
        Event::fake();
        $this->failOne();

        Event::assertDispatchedTimes(UnitsStartedFailing::class, 1);
    }

    public function testItWarnsInTheLogOfTheApplication(): void
    {
        $logged = [];
        Event::listen(static function (MessageLogged $message) use (&$logged): void {
            $logged[] = [$message->level, $message->context['units'] ?? null];
        });
        $this->register('a', 'b');
        $this->soleClaim()->run($this->work(), 'p', 60, static fn(array $units) => $units[0]->fail('boom'));

        self::assertSame([['warning', ['b']]], $logged);
    }

    // ---- what is published

    public function testTheConfigurationIsPublishedAndNeverRequired(): void
    {
        $config = $this->publish('sole-claim-config', 'config/sole-claim.php');
        self::assertSame(['connection' => null, 'table' => 'work_units'], require $config);

        config(['sole-claim' => ['table' => 'mine']]); // an old copy, from before a new option existed
        $this->application()->register(SoleClaimServiceProvider::class, force: true);
        self::assertSame(['connection' => null, 'table' => 'mine'], config('sole-claim'));
    }

    public function testThePublishedMigrationCreatesTheTableOfTheSchemaFile(): void
    {
        $this->publish('sole-claim-migrations', 'database/migrations/*_create_work_units_table.php');
        $migrated = "{$this->table}_migrated";
        config(['database.migrations.table' => "{$this->table}_log", 'sole-claim.table' => $migrated, 'sole-claim.connection' => 'other', 'database.connections.main.database' => 'not_there']);
        DB::purge('main');
        config(['database.default' => 'other']);
        try {
            $this->console('migrate', ['--force' => true]);

            self::assertSame(
                static::engine()->describe($this->table),
                str_replace($migrated, $this->table, static::engine()->describe($migrated)),
            );
            $this->register('a');

            $this->console('migrate:rollback', ['--force' => true]);
            self::assertFalse(Schema::connection('other')->hasTable($migrated));
        } finally {
            Schema::connection('other')->dropIfExists("{$this->table}_log");
            Schema::connection('other')->dropIfExists($migrated);
        }
    }

    public function testPublishingTwiceDoesNotCreateTheTableTwice(): void
    {
        config(['database.migrations.update_date_on_publish' => true]); // as in a new application
        $this->application()->register(SoleClaimServiceProvider::class, force: true);
        $this->publish('sole-claim-migrations', 'database/migrations/*_create_work_units_table.php');
        $this->travel(1)->minutes();
        $this->publish('sole-claim-migrations', 'database/migrations/*_create_work_units_table.php');
    }

    /** Laravel migrates through the "direct" version of a connection, if it has one, and pretends on that one only. */
    public function testPretendingToMigrateCreatesNothing(): void
    {
        $this->publish('sole-claim-migrations', 'database/migrations/*_create_work_units_table.php');
        $table = "{$this->table}_pretended";
        config(['database.connections.other.direct' => ['host' => static::engine()->config()['host']], 'sole-claim.connection' => 'other', 'sole-claim.table' => $table, 'database.migrations.table' => "{$this->table}_log"]);
        DB::purge('other');
        try {
            self::assertSame(0, Artisan::call('migrate', ['--force' => true, '--pretend' => true]));
            self::assertStringContainsString("CREATE TABLE $table", Artisan::output());
            self::assertFalse(Schema::connection('other')->hasTable($table));
        } finally {
            Schema::connection('other')->dropIfExists($table);
            Schema::connection('main')->dropIfExists("{$this->table}_log");
        }
    }

    public function testTheMigrationUsesThePrefixToo(): void
    {
        $prefix = "{$this->table}_x_";
        config(['database.connections.prefixed' => ['prefix' => $prefix] + static::engine()->config(), 'sole-claim.connection' => 'prefixed', 'sole-claim.table' => 'units']);
        $migration = require $this->publish('sole-claim-migrations', 'database/migrations/*_create_work_units_table.php');
        self::assertIsObject($migration);
        try {
            self::assertTrue(is_callable([$migration, 'up']) && is_callable([$migration, 'down']));
            DB::usingConnection('prefixed', $migration->up(...));
            $this->register('a');
            self::assertSame(1, DB::connection('prefixed')->table('units')->count());
            DB::usingConnection('prefixed', $migration->down(...));
            self::assertFalse(Schema::connection('prefixed')->hasTable('units'));
        } finally {
            Schema::connection('prefixed')->dropIfExists('units');
        }
    }

    public function testTheMigrationRefusesAnotherEngine(): void
    {
        $migration = require $this->publish('sole-claim-migrations', 'database/migrations/*_create_work_units_table.php');
        config(['database.connections.lite' => ['driver' => 'sqlite', 'database' => ':memory:'], 'sole-claim.connection' => 'lite']);
        self::assertTrue(is_object($migration) && is_callable([$migration, 'up']));

        $this->expectExceptionMessage('MySQL or PostgreSQL');
        DB::usingConnection('lite', $migration->up(...));
    }

    // ---- inside the transaction that RefreshDatabase or DatabaseTransactions opens around a test

    public function testAJobCanBeTestedInsideTheTransactionOfATest(): void
    {
        $this->wrap('main');
        $this->register('a', 'b');
        $committed = new \ArrayObject();
        $result = $this->soleClaim()->run($this->work(), 'p', 60, function (array $units) use ($committed): void {
            self::assertTrue($units[0]->complete('done', function () use ($committed): void {
                $this->insertEffect(1);
                DB::afterCommit(static fn() => $committed->append('after'));
                self::assertCount(0, $committed);
            }));
            self::assertCount(1, $committed);
            $units[1]->fail('boom');
        });

        self::assertSame([1, 1, 1], [$result->completed, $result->failed, DB::transactionLevel()]);
        self::assertSame(1, DB::table("{$this->table}_effects")->count());
        self::assertSame([[], []], [$this->effects(), $this->outcomes()], 'nothing of it is really committed');
    }

    public function testATransactionOfTheUserIsStillSeenInsideATest(): void
    {
        $this->wrap('main');

        $this->expectException(InvalidUsage::class);
        $this->expectExceptionMessage('register() was called inside an open transaction');
        DB::transaction(fn() => $this->register('a'));
    }

    public function testATransactionLeftOpenInsideATestIsUndoneAndTheOneOfTheTestSurvives(): void
    {
        $this->wrap('main');
        $this->register('a');
        try {
            $this->soleClaim()->run($this->work(), 'p', 60, function (): void {
                DB::beginTransaction();
                $this->insertEffect(1);
            });
            self::fail('It must throw.');
        } catch (InvalidUsage $e) {
            self::assertStringContainsString('still open', $e->getMessage());
        }

        self::assertSame([1, 0, 1], [DB::transactionLevel(), DB::table("{$this->table}_effects")->count(), $this->soleClaim()->status($this->work())[0]->failed]);
    }

    /** A deadlock ends the transaction of the test as well: there is nothing to repeat from. */
    public function testInsideATestNothingIsRepeated(): void
    {
        $this->wrap('main');
        $this->register('a');
        $guards = 0;
        DB::listen(static function () use (&$guards): void {
            $guards++;
            $e = new \PDOException('simulated');
            $e->errorInfo = ['40001', 0, 'simulated'];
            throw $e;
        });
        try {
            $this->register('b');
            self::fail('It must throw.');
        } catch (\PDOException) {
        }

        self::assertSame(1, $guards);
    }

    public function testOnlyTheConnectionsOfTheTestAreWrapped(): void
    {
        $this->wrap('other');
        $this->register('a');
        self::assertSame(['a' => null], $this->outcomes(), 'it was really committed');

        $this->expectException(InvalidUsage::class);
        DB::transaction(fn() => $this->register('b'));
    }

    // ---- the example of the documentation

    public function testTheExampleJobGivesEachWebhookItsOutcome(): void
    {
        Http::fake([
            '*/ok' => Http::response(),
            '*/gone' => Http::response('', 410),
            '*/broken' => Http::response('', 500),
        ]);
        $this->registerFor(DeliverWebhooks::workload(), '1:ok', '1:gone', '1:broken');
        DeliverWebhooks::dispatchSync('p');

        self::assertSame(['1:broken' => null, '1:gone' => 'abandoned', '1:ok' => 'delivered'], $this->outcomes());
        self::assertSame(1, $this->soleClaim()->status(DeliverWebhooks::workload())[0]->failed);
        Http::assertSent(static fn(Request $request): bool => $request->hasHeader('Idempotency-Key', hash('sha256', "webhooks\0" . '1:ok')));
    }

    public function testTheExampleJobStopsWhenTheEndpointIsDown(): void
    {
        Http::fake(static fn(): never => throw new ConnectionException('down'));
        $this->registerFor(DeliverWebhooks::workload(), '1:a', '1:b');
        DeliverWebhooks::dispatchSync('p');

        $status = $this->soleClaim()->status(DeliverWebhooks::workload())[0];
        self::assertSame([1, 1], [$status->failed, $status->waiting]);
        Http::assertSentCount(0);
    }

    public function testTheExampleTaskRegistersAndDispatchesAJobPerEndpoint(): void
    {
        DB::statement('CREATE TEMPORARY TABLE events (id INT, type VARCHAR(20), created_at TIMESTAMP NULL)');
        DB::statement('CREATE TEMPORARY TABLE subscriptions (id INT, event_type VARCHAR(20), endpoint_id VARCHAR(20), active BOOLEAN)');
        DB::table('events')->insert([['id' => 1, 'type' => 'paid', 'created_at' => now()], ['id' => 2, 'type' => 'paid', 'created_at' => now()->subWeek()]]);
        DB::table('subscriptions')->insert([
            ['id' => 7, 'event_type' => 'paid', 'endpoint_id' => 'ep-1', 'active' => true],
            ['id' => 8, 'event_type' => 'paid', 'endpoint_id' => 'ep-2', 'active' => true],
            ['id' => 9, 'event_type' => 'paid', 'endpoint_id' => 'ep-3', 'active' => false],
        ]);
        Queue::fake();
        require __DIR__ . '/../../../examples/laravel/routes/console.php';
        $tasks = $this->application()->make(Schedule::class)->events();
        self::assertCount(1, $tasks);
        $tasks[0]->run($this->application());

        self::assertSame(['1:7' => null, '1:8' => null], $this->outcomes());
        Queue::assertPushed(DeliverWebhooks::class, 2);
    }

    // ----

    private function application(): Application
    {
        self::assertInstanceOf(Application::class, $this->app);

        return $this->app;
    }

    private function soleClaim(): SoleClaim
    {
        return $this->application()->make(SoleClaim::class);
    }

    private function work(): Workload
    {
        return new Workload('w', chunkSize: 10, worstChunkSeconds: 10, leaseSeconds: 60);
    }

    private function register(string ...$keys): void
    {
        $this->registerFor($this->work(), ...$keys);
    }

    private function registerFor(Workload $workload, string ...$keys): void
    {
        self::assertSame(count($keys), $this->soleClaim()->register($workload, Source::iterable(array_fill_keys($keys, 'p')))->registered);
    }

    private function failOne(): void
    {
        $this->register('a');
        $this->soleClaim()->run($this->work(), 'p', 60, static function (array $units): void {
            foreach ($units as $unit) {
                $unit->key === 'a' ? $unit->fail('boom') : self::assertTrue($unit->completeWithoutWriting('done'));
            }
        });
    }

    private function insertEffect(int $id): void
    {
        DB::table("{$this->table}_effects")->insert(['id' => $id, 'note' => 'x']);
    }

    /** @return list<int> the committed ones */
    private function effects(): array
    {
        return array_map(intval(...), static::engine()->connect()->query("SELECT id FROM {$this->table}_effects ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN)); // @phpstan-ignore-line
    }

    /** @return array<array-key, mixed> the committed ones, by unit */
    private function outcomes(): array
    {
        return static::engine()->connect()->query("SELECT unit_key, outcome FROM {$this->table} ORDER BY unit_key")->fetchAll(\PDO::FETCH_KEY_PAIR); // @phpstan-ignore-line
    }

    /** What the trait does before each test, on the connections of $connectionsToTransact. */
    private function wrap(string $connection): void
    {
        $test = new class ($this->application(), [$connection], $this->beforeApplicationDestroyed(...)) {
            use DatabaseTransactions;

            /** @param list<string> $connectionsToTransact */
            public function __construct(protected Application $app, protected array $connectionsToTransact, private readonly \Closure $atTheEnd) {}

            protected function beforeApplicationDestroyed(\Closure $undo): void
            {
                ($this->atTheEnd)($undo);
            }
        };
        $test->beginDatabaseTransaction();
        self::assertInstanceOf(DatabaseTransactionsManager::class, $this->application()->make('db.transactions'));
    }

    /** @param array<string, mixed> $options */
    private function console(string $command, array $options): void
    {
        self::assertSame(0, $this->withoutMockingConsoleOutput()->artisan($command, $options), Artisan::output());
    }

    private function publish(string $tag, string $expected): string
    {
        $this->console('vendor:publish', ['--tag' => $tag]);
        $files = glob("{$this->published}/$expected");
        self::assertIsArray($files);
        self::assertCount(1, $files, "$tag publishes $expected");

        return $files[0];
    }
}
