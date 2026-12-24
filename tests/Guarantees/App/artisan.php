<?php

declare(strict_types=1);

// The smallest application that runs real workers. Its folder is a temporary one, made by Site.

use Illuminate\Foundation\Application;
use SoleClaim\Laravel\SoleClaimServiceProvider;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__ . '/../../../vendor/autoload.php';

exit(Application::configure((string) getenv('SITE'))
    ->withProviders([SoleClaimServiceProvider::class])
    ->withCommands([__DIR__ . '/console.php'])
    ->withExceptions()
    ->create()
    ->handleCommand(new ArgvInput()));
