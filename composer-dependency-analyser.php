<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// The bridge only loads inside a Laravel application, which brings its own illuminate/* packages:
// composer.json bounds their versions with "conflict" instead of requiring them.
return new Configuration()
    ->ignoreErrorsOnPath(__DIR__ . '/src/Laravel', [ErrorType::SHADOW_DEPENDENCY]);
