<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

/** Runs a closure in another process, with its own connections, while the test goes on. */
final class Background
{
    /** @param resource $pipe */
    private function __construct(private readonly int $pid, private $pipe) {}

    /**
     * Returns once $work calls the closure it receives.
     *
     * @param \Closure(\Closure(): void): void $work
     */
    public static function run(\Closure $work): self
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid = pcntl_fork();
        if ($pair === false || $pid === -1) {
            throw new \RuntimeException('Cannot start another process.');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            try {
                $work(static function () use ($pair): void {
                    fwrite($pair[1], "ready\n");
                });
                fwrite($pair[1], 'done');
            } catch (\Throwable $e) {
                fwrite($pair[1], $e::class . ': ' . $e->getMessage());
            }
            // Without destructors: they would close the connections inherited from the test.
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($pair[1]);
        $first = fgets($pair[0]);
        if ($first !== "ready\n") {
            throw new \RuntimeException('The other process failed: ' . $first);
        }

        return new self($pid, $pair[0]);
    }

    /** Waits for the end and fails if the closure failed. */
    public function wait(): void
    {
        $result = stream_get_contents($this->pipe);
        pcntl_waitpid($this->pid, $status);
        if ($result !== 'done') {
            throw new \RuntimeException('The other process failed: ' . $result);
        }
    }
}
