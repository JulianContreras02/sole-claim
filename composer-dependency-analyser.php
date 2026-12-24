<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// The bridge only loads inside a Laravel application, which brings its own illuminate/* packages:
// composer.json bounds their versions with "conflict" instead of requiring them.
return new Configuration()
    // Only read if present: without it nothing is going to kill the process on time.
    ->ignoreErrorsOnExtension('ext-pcntl', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    // Its constants are only read on a MySQL connection, which cannot exist without it.
    ->ignoreErrorsOnExtension('ext-pdo_mysql', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->ignoreErrorsOnPaths([__DIR__ . '/src/Laravel', __DIR__ . '/tests/Laravel', __DIR__ . '/tests/Guarantees', __DIR__ . '/examples/laravel'], [ErrorType::SHADOW_DEPENDENCY]);
