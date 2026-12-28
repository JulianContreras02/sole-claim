<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Guarantees\Support;

use SoleClaim\Tests\Support\Engine;

/** One installation of the small application of these tests: its database, its folder and its processes. */
final class Site
{
    private const string ARTISAN = __DIR__ . '/../App/artisan.php';
    private const int LEASE_SECONDS = 3;

    /** More than any process here needs: reaching it is a failure. */
    private const int PATIENCE_SECONDS = 40;

    private readonly string $path;

    private readonly string $database;

    private readonly \PDO $db;

    /** @var array<int, resource> by process id */
    private array $running = [];

    public function __construct(private readonly Engine $engine)
    {
        $name = 'sole_claim_' . bin2hex(random_bytes(6));
        $this->path = sys_get_temp_dir() . "/$name";
        foreach (['bootstrap/cache', 'config', 'database/migrations', 'storage/logs', 'storage/framework/cache', 'storage/framework/views'] as $folder) {
            mkdir("{$this->path}/$folder", recursive: true);
        }
        $this->database = $name;
        $this->engine->connect()->exec("CREATE DATABASE {$this->database}");
        $this->db = new \PDO($this->dsn(), options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $id = $engine === Engine::MySql ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'BIGSERIAL PRIMARY KEY';
        $this->db->exec("CREATE TABLE calls (id $id, unit_key VARCHAR(50), pid INT, php_time BIGINT, at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        // Without a unique key, on purpose: a result written twice has to be visible.
        $this->db->exec("CREATE TABLE effects (id $id, unit_key VARCHAR(50), pid INT)");
        // As the README tells the user to.
        $this->artisan('vendor:publish', '--tag=sole-claim-migrations');
        $this->artisan('make:queue-table');
        $this->artisan('make:queue-failed-table');
        $this->artisan('migrate', '--force');
    }

    /** @return string what the application logged, to understand a failure */
    public function close(): string
    {
        foreach (array_keys($this->running) as $pid) {
            $this->kill($pid);
        }
        $log = '';
        foreach (['storage/logs/laravel.log', 'output'] as $file) {
            $log .= "--- $file\n" . (is_file("{$this->path}/$file") ? substr((string) file_get_contents("{$this->path}/$file"), 0, 3000) : '') . "\n";
        }
        $this->engine->connect()->exec("DROP DATABASE {$this->database}" . ($this->engine === Engine::PgSql ? ' WITH (FORCE)' : ''));
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->path);

        return $log;
    }

    // ---- commands

    public function register(int $units): void
    {
        $this->artisan('app:register', (string) $units);
    }

    /** @param array<string, string> $env */
    public function dispatch(int $times, array $env = []): void
    {
        $this->finish($this->start(['app:dispatch', (string) $times], $env));
    }

    /**
     * A worker that ends after $jobs jobs.
     *
     * @param array<string, string> $env
     */
    public function worker(array $env = [], ?string $clock = null, int $jobs = 1): int
    {
        return $this->start(['queue:work', '--sleep=0.05', '--tries=5', "--max-jobs=$jobs"], $env, $clock);
    }

    /**
     * A new job and a worker for it.
     *
     * @param array<string, string> $env
     *
     * @return int the signal that ended the worker, or 0
     */
    public function round(array $env = []): int
    {
        $this->dispatch(1, $env);

        return $this->finish($this->worker($env));
    }

    /**
     * @param non-empty-list<string> $command
     * @param array<string, string>  $env
     * @param string|null            $clock   as libfaketime wants it: '+5h'
     */
    public function start(array $command, array $env = [], ?string $clock = null): int
    {
        if ($clock !== null) {
            $library = glob('/usr/lib/*/faketime/libfaketime.so.1');
            // Only the time of day: a wrong clock does not make time go faster.
            $env += ['LD_PRELOAD' => $library === false || $library === [] ? throw new \LogicException('Install faketime.') : $library[0], 'FAKETIME' => $clock, 'FAKETIME_DONT_FAKE_MONOTONIC' => '1'];
        }
        $config = $this->engine->config();

        return $this->open([PHP_BINARY, self::ARTISAN, ...$command], $env + [
            'SITE' => $this->path,
            'RECEIVER_DSN' => $this->dsn(),
            'APP_ENV' => 'production',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'single',
            'QUEUE_CONNECTION' => 'database',
            'DB_CONNECTION' => $config['driver'],
            'DB_HOST' => $config['host'],
            'DB_PORT' => $config['port'],
            'DB_DATABASE' => $this->database,
            'DB_USERNAME' => $config['username'],
            'DB_PASSWORD' => $config['password'],
        ] + getenv());
    }

    /** @return int the signal that ended it, or 0 */
    public function finish(int $pid): int
    {
        $limit = microtime(true) + self::PATIENCE_SECONDS;
        $status = proc_get_status($this->running[$pid]);
        while ($status['running']) {
            if (microtime(true) > $limit) {
                throw new \RuntimeException("Process $pid does not end: {$status['command']}");
            }
            usleep(10_000);
            $status = proc_get_status($this->running[$pid]);
        }
        unset($this->running[$pid]);

        return $status['signaled'] ? $status['termsig'] : 0;
    }

    public function kill(int $pid): int
    {
        posix_kill($pid, SIGKILL);

        return $this->finish($pid);
    }

    // ---- what the tests make happen

    /** @return int the database session of the process that stopped */
    public function waitUntilStopped(): int
    {
        $this->waitFor(fn(): bool => is_file("{$this->path}/stopped"));

        return (int) file_get_contents("{$this->path}/stopped");
    }

    public function go(): void
    {
        touch("{$this->path}/go");
    }

    public function letTheLeaseExpire(): void
    {
        usleep(self::LEASE_SECONDS * 1_000_000 + 300_000);
    }

    public function cutSession(int $session): void
    {
        $this->db->exec($this->engine === Engine::MySql ? "KILL $session" : "DO \$\$ BEGIN PERFORM pg_terminate_backend($session); END \$\$");
    }

    /** @return array<string, string> settings of a worker that reaches the engine through a proxy that can lose an answer */
    public function throughAProxy(): array
    {
        $config = $this->engine->config();
        $this->open([PHP_BINARY, __DIR__ . '/../App/proxy.php'], ['ENGINE' => "{$config['host']}:{$config['port']}", 'FLAG' => "{$this->path}/cut"] + getenv(), "{$this->path}/port");
        $port = '';
        $this->waitFor(function () use (&$port): bool {
            $port = trim((string) file_get_contents("{$this->path}/port"));

            return $port !== '';
        });

        return ['DB_HOST' => '127.0.0.1', 'DB_PORT' => $port];
    }

    public function answerWasLost(): bool
    {
        return is_file("{$this->path}/cut.done");
    }

    // ---- what happened

    /** @return list<string> */
    public function unclosed(): array
    {
        return array_map(strval(...), array_column($this->rows("SELECT unit_key FROM work_units WHERE state <> 'completed' ORDER BY id"), 'unit_key'));
    }

    /** @return array<string, int> how many times each result was written */
    public function effects(): array
    {
        $times = [];
        foreach ($this->rows('SELECT unit_key, COUNT(*) AS n FROM effects GROUP BY unit_key') as $row) {
            $times[(string) $row['unit_key']] = (int) $row['n'];
        }

        /** @var array<string, int> keys like "unit-001" are never numbers */
        return $times;
    }

    /** @return list<string> */
    public function unitsCalledTwice(): array
    {
        return array_map(strval(...), array_column($this->rows('SELECT unit_key FROM calls GROUP BY unit_key HAVING COUNT(*) > 1 ORDER BY MIN(id)'), 'unit_key'));
    }

    /** Seconds that the clock of the process was ahead of the one of the engine. */
    public function clockOfTheLastCall(): int
    {
        $at = $this->engine === Engine::MySql ? 'UNIX_TIMESTAMP(at)' : 'EXTRACT(EPOCH FROM at::timestamptz)::bigint';

        return (int) $this->rows("SELECT php_time - $at AS ahead FROM calls ORDER BY id DESC LIMIT 1")[0]['ahead'];
    }

    public function jobsInTheQueue(): int
    {
        return (int) $this->rows('SELECT COUNT(*) AS n FROM jobs')[0]['n'];
    }

    // ----

    private function artisan(string $command, string ...$arguments): void
    {
        $pid = $this->start([$command, ...array_values($arguments)]);
        $process = $this->running[$pid];
        $this->finish($pid);
        if (proc_get_status($process)['exitcode'] > 0) {
            throw new \RuntimeException('Failed: ' . implode(' ', [$command, ...$arguments]) . "\n" . file_get_contents("{$this->path}/output"));
        }
    }

    /**
     * @param non-empty-list<string> $command
     * @param array<string, string>  $env
     */
    private function open(array $command, array $env, ?string $output = null): int
    {
        $output ??= "{$this->path}/output";
        // setpriv replaces itself with the command. The kernel kills it if the test dies, however it dies: no worker is left behind.
        $process = proc_open(['setpriv', '--pdeathsig', 'KILL', ...$command], [['file', '/dev/null', 'r'], ['file', $output, 'a'], ['file', "{$this->path}/output", 'a']], $pipes, null, $env);
        if ($process === false) {
            throw new \RuntimeException('Cannot start another process.');
        }
        $pid = proc_get_status($process)['pid'];
        $this->running[$pid] = $process;

        return $pid;
    }

    /** @param \Closure(): bool $condition */
    private function waitFor(\Closure $condition): void
    {
        $limit = microtime(true) + self::PATIENCE_SECONDS;
        while (! $condition()) {
            if (microtime(true) > $limit) {
                throw new \RuntimeException('What the test waits for does not happen.');
            }
            usleep(10_000);
            clearstatcache();
        }
    }

    private function dsn(): string
    {
        $config = $this->engine->config();

        return "{$config['driver']}:host={$config['host']};port={$config['port']};dbname={$this->database};user={$config['username']};password={$config['password']}";
    }

    /** @return non-empty-list<array<string, scalar|null>>|list<array<string, scalar|null>> */
    private function rows(string $sql): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute();

        /** @var list<array<string, scalar|null>> */
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
