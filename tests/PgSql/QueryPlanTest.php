<?php

declare(strict_types=1);

namespace SoleClaim\Tests\PgSql;

use SoleClaim\Tests\Contract\QueryPlanContract;
use SoleClaim\Tests\Support\Engine;

final class QueryPlanTest extends QueryPlanContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
