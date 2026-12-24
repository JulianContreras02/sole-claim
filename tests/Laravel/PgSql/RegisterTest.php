<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\PgSql;

use SoleClaim\Tests\Laravel\Support\ThroughLaravel;
use SoleClaim\Tests\PgSql\RegisterTest as Core;

final class RegisterTest extends Core
{
    use ThroughLaravel;
}
