<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\Tests\Contract\QueryPlanContract;
use SoleClaim\Tests\Support\Engine;

final class QueryPlanTest extends QueryPlanContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
