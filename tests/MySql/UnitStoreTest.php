<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\Tests\Contract\UnitStoreContract;
use SoleClaim\Tests\Support\Engine;

class UnitStoreTest extends UnitStoreContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
