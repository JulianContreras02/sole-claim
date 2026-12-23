<?php

declare(strict_types=1);

namespace SoleClaim\Laravel\Internal;

use Illuminate\Contracts\Events\Dispatcher;
use Psr\EventDispatcher\EventDispatcherInterface;

/** @internal Laravel's dispatcher does not implement PSR-14. */
final readonly class EventDispatcher implements EventDispatcherInterface
{
    public function __construct(private Dispatcher $events) {}

    public function dispatch(object $event): object
    {
        $this->events->dispatch($event);

        return $event;
    }
}
