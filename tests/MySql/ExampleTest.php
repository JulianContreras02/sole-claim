<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\Tests\Contract\ExampleContract;
use SoleClaim\Tests\Support\Engine;

class ExampleTest extends ExampleContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
