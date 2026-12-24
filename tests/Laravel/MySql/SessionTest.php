<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\MySql;

use SoleClaim\Tests\Laravel\Contract\SessionContract;
use SoleClaim\Tests\Support\Engine;

final class SessionTest extends SessionContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
