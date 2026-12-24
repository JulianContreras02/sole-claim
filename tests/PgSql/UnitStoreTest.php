<?php

declare(strict_types=1);

namespace SoleClaim\Tests\PgSql;

use SoleClaim\Tests\Contract\UnitStoreContract;
use SoleClaim\Tests\Support\Engine;

class UnitStoreTest extends UnitStoreContract
{
    protected static function engine(): Engine
    {
        return Engine::PgSql;
    }
}
