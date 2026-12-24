<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Laravel\PgSql;

use SoleClaim\Tests\Laravel\Support\ThroughLaravel;
use SoleClaim\Tests\PgSql\RunTest as Core;

final class RunTest extends Core
{
    use ThroughLaravel;

    protected function killOwnSession(): void
    {
        $this->laravel()->setReconnector(static fn(): never => throw new \PDOException('The server is down.'));
        parent::killOwnSession();
    }
}
