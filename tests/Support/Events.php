<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

use Psr\EventDispatcher\EventDispatcherInterface;

/** Keeps what was dispatched, and optionally does something with it, as a listener would. */
final class Events implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $seen = [];

    /** @param (\Closure(object): void)|null $listener */
    public function __construct(private readonly ?\Closure $listener = null) {}

    public function dispatch(object $event): object
    {
        $this->seen[] = $event;
        if ($this->listener !== null) {
            ($this->listener)($event);
        }

        return $event;
    }
}
