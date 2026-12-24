<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\PgSql;

use SoleClaim\Tests\Laravel\Support\ThroughLaravel;
use SoleClaim\Tests\PgSql\ReadsTest as Core;

final class ReadsTest extends Core
{
    use ThroughLaravel;
}
