<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Guarantees\PgSql;

use SoleClaim\Tests\Guarantees\RaceContract;
use SoleClaim\Tests\Support\Engine;

final class RaceTest extends RaceContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
