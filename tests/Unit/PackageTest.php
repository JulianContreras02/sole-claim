<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SoleClaim\Laravel\SoleClaimServiceProvider;

final class PackageTest extends TestCase
{
    /** Testbench registers the provider by hand, so no other test would notice that Laravel cannot discover it. */
    public function testLaravelCanDiscoverTheProvider(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($composer);
        self::assertSame(['laravel' => ['providers' => [SoleClaimServiceProvider::class]]], $composer['extra'] ?? null);
    }
}
