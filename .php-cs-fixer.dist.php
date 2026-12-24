<?php

declare(strict_types=1);

return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    ->setUnsupportedPhpVersionAllowed(false)
    ->setRules([
        '@PER-CS' => true,
        '@PHP8x5Migration' => true,
        'declare_strict_types' => true,
        'no_unused_imports' => true,
        'ordered_imports' => true,
        'strict_comparison' => true,
        'strict_param' => true,
    ])
    ->setFinder(
        PhpCsFixer\Finder::create()
            ->in([__DIR__ . '/dev', __DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/examples'])
            ->append([__FILE__, __DIR__ . '/composer-dependency-analyser.php']),
    );
