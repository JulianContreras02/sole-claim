<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\Tests\Contract\ReadsContract;
use SoleClaim\Tests\Support\Engine;

final class ReadsTest extends ReadsContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
