<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\MySql;

use SoleClaim\Tests\Laravel\Support\ThroughLaravel;
use SoleClaim\Tests\MySql\ConnectionTest as Core;

final class ConnectionTest extends Core
{
    use ThroughLaravel;
}
