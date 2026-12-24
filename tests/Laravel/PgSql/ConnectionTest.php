<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\PgSql;

use SoleClaim\Tests\Laravel\Support\ThroughLaravel;
use SoleClaim\Tests\PgSql\ConnectionTest as Core;

final class ConnectionTest extends Core
{
    use ThroughLaravel;
}
