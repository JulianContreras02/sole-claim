<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\PgSql;

use SoleClaim\Tests\Laravel\Contract\SessionContract;
use SoleClaim\Tests\Support\Engine;

final class SessionTest extends SessionContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
