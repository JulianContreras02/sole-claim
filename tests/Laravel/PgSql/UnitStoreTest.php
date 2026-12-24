<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\PgSql;

use SoleClaim\Tests\Laravel\Support\ThroughLaravel;
use SoleClaim\Tests\PgSql\UnitStoreTest as Core;

final class UnitStoreTest extends Core
{
    use ThroughLaravel;
}
