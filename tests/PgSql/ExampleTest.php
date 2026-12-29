<?php

declare(strict_types=1);

namespace SoleClaim\Tests\PgSql;

use SoleClaim\Tests\Contract\ExampleContract;
use SoleClaim\Tests\Support\Engine;

class ExampleTest extends ExampleContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
