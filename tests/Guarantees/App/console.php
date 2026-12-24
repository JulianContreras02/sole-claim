<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Tests\Guarantees\App\Deliver;
use SoleClaim\Tests\Guarantees\Support\Sabotage;

// Only for the negative controls. Everything else gets the one that the package binds.
if (is_string($guard = getenv('SABOTAGE')) && $guard !== '') {
    app()->bind(SoleClaim::class, static fn(): SoleClaim => Sabotage::inLaravel($guard));
}

Artisan::command('app:register {units}', function (SoleClaim $soleClaim): void {
    $keys = array_map(static fn(int $i): string => sprintf("unit-%03d", $i), range(1, (int) $this->argument('units')));
    $result = $soleClaim->register(Deliver::workload(), Source::iterable(array_fill_keys($keys, 'p')));
    $this->info("{$result->registered} registered");
});

Artisan::command('app:dispatch {times}', function (): void {
    for ($i = (int) $this->argument('times'); $i > 0; $i--) {
        Deliver::dispatch();
    }
});

Artisan::command('app:deliver', function (): void {
    Deliver::dispatchSync();
});
