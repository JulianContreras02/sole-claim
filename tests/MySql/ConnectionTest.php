<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\Tests\Contract\ConnectionContract;
use SoleClaim\Tests\Support\Engine;

final class ConnectionTest extends ConnectionContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
