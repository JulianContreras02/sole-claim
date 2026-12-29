<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Contract;

use SoleClaim\Tests\Support\Engine;
use SoleClaim\Tests\Support\EngineTestCase;

/** examples/plain-php.php as cron would run it: another process, and a service that answers over HTTP. */
abstract class ExampleContract extends EngineTestCase
{
    private string $database;

    private string $log;

    /** @var resource */
    private $service;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = Engine::table() . '_example';
        $this->db->exec("DROP DATABASE IF EXISTS {$this->database}");
        $this->db->exec("CREATE DATABASE {$this->database}");

        $this->log = (string) tempnam(sys_get_temp_dir(), 'invoicing');
        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($free);
        $address = (string) stream_socket_get_name($free, false);
        fclose($free);
        $this->url = "http://$address";
        $this->service = $this->start(['-S', $address, __DIR__ . '/../Support/invoicing-api.php'], ['INVOICING_LOG' => $this->log]);
        for ($i = 0; @stream_socket_client("tcp://$address", timeout: 1) === false; $i++) {
            self::assertLessThan(100, $i, 'The service does not start.');
            usleep(50_000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->service, SIGKILL);
        proc_close($this->service);
        unlink($this->log);
        $this->db->exec("DROP DATABASE {$this->database}");
        parent::tearDown();
    }

    public function testItInvoicesEachPaidOrderOnce(): void
    {
        $shop = static::engine()->connectTo($this->database);
        foreach (explode(';', (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(__DIR__ . '/../../resources/schema/' . static::engine()->value . '.sql'))) as $statement) {
            if (trim($statement) !== '') {
                $shop->exec($statement);
            }
        }
        $shop->exec('CREATE TABLE orders (id INT PRIMARY KEY, store_id INT, paid_at TIMESTAMP NULL)');
        $shop->exec('CREATE TABLE invoices (order_id INT PRIMARY KEY, number VARCHAR(20))');
        $shop->exec("INSERT INTO orders VALUES (1, 7, CURRENT_TIMESTAMP), (2, 7, CURRENT_TIMESTAMP), (3, 8, CURRENT_TIMESTAMP), (4, 8, NULL), (5, 8, '2020-01-01 00:00:00')");
        $invoices = fn(): array => array_column($this->rows('SELECT order_id, number FROM invoices ORDER BY order_id', db: $shop), 'number', 'order_id');

        $this->cron();
        self::assertSame([1 => 'INV-1', 3 => 'INV-3'], $invoices(), 'the service rejected the order 2');

        $this->cron();
        $this->cron();
        self::assertSame([1 => 'INV-1', 2 => 'INV-2', 3 => 'INV-3'], $invoices());
        $calls = array_count_values(explode("\n", trim((string) file_get_contents($this->log))));
        ksort($calls);
        self::assertSame([1, 2, 1], array_values($calls), 'the second call of the order 2 carries the same key');
    }

    private function cron(): void
    {
        $config = static::engine()->config();
        $process = $this->start([__DIR__ . '/../../examples/plain-php.php'], [
            'DB_DSN' => "{$config['driver']}:host={$config['host']};port={$config['port']};dbname={$this->database}",
            'DB_USER' => $config['username'],
            'DB_PASSWORD' => $config['password'],
            'INVOICING_URL' => $this->url,
        ]);
        self::assertSame(0, proc_close($process));
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     *
     * @return resource
     */
    private function start(array $arguments, array $environment)
    {
        $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, env_vars: $environment + getenv());
        self::assertIsResource($process);

        return $process;
    }
}
