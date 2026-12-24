<?php

declare(strict_types=1);

namespace SoleClaim\Tests\PgSql;

use SoleClaim\Tests\Contract\ReadsContract;
use SoleClaim\Tests\Support\Engine;

class ReadsTest extends ReadsContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
