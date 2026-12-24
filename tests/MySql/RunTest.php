<?php

declare(strict_types=1);

namespace SoleClaim\Tests\MySql;

use SoleClaim\Tests\Contract\RunContract;
use SoleClaim\Tests\Support\Engine;

final class RunTest extends RunContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
