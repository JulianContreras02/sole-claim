<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Guarantees\MySql;

use SoleClaim\Tests\Guarantees\WorkersContract;
use SoleClaim\Tests\Support\Engine;

final class WorkersTest extends WorkersContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
