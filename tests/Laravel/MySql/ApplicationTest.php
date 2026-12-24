<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\MySql;

use SoleClaim\Tests\Laravel\Contract\ApplicationContract;
use SoleClaim\Tests\Support\Engine;

final class ApplicationTest extends ApplicationContract
{
    protected static function engine(): Engine
    {
        return Engine::MySql;
    }
}
