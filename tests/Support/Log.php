<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

use Psr\Log\AbstractLogger;

/** Keeps what was logged. */
final class Log extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param mixed        $level
     * @param array<mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => is_string($level) ? $level : 'unknown', 'message' => (string) $message, 'context' => $context];
    }

    /** @return array<mixed>|null context of the first record whose message contains $text */
    public function context(string $text): ?array
    {
        foreach ($this->records as $record) {
            if (str_contains($record['message'], $text)) {
                return $record['context'];
            }
        }

        return null;
    }
}
