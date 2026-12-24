<?php

declare(strict_types=1);

namespace SoleClaim\Tests\PgSql;

use SoleClaim\Tests\Contract\RegisterContract;
use SoleClaim\Tests\Support\Engine;

final class RegisterTest extends RegisterContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
