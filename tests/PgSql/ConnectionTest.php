<?php

declare(strict_types=1);

namespace SoleClaim\Tests\PgSql;

use SoleClaim\Tests\Contract\ConnectionContract;
use SoleClaim\Tests\Support\Engine;

final class ConnectionTest extends ConnectionContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
