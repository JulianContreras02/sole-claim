<?php

declare(strict_types=1);

namespace SoleClaim\Laravel;

use Illuminate\Support\ServiceProvider;

/** Discovered by Laravel. Binds SoleClaim and publishes "sole-claim-config" and "sole-claim-migrations". */
final class SoleClaimServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        throw new \LogicException('Not implemented');
    }

    public function boot(): void
    {
        throw new \LogicException('Not implemented');
    }
}
