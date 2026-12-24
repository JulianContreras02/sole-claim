<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\Tests\Contract\RegisterContract;
use SoleClaim\Tests\Support\Engine;

final class RegisterTest extends RegisterContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
