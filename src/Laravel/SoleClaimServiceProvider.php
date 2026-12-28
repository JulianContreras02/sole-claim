<?php

declare(strict_types=1);

namespace SoleClaim\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;
use SoleClaim\Internal\SqlConnection;
use SoleClaim\Laravel\Internal\EventDispatcher;
use SoleClaim\Laravel\Internal\IlluminateSession;
use SoleClaim\SoleClaim;

/** Discovered by Laravel. Binds SoleClaim and publishes "sole-claim-config" and "sole-claim-migrations". */
final class SoleClaimServiceProvider extends ServiceProvider
{
    private const string RESOURCES = __DIR__ . '/../../resources';

    public function register(): void
    {
        $this->mergeConfigFrom(self::RESOURCES . '/config/sole-claim.php', 'sole-claim');

        // Not a singleton: it would keep the events, the log and the configuration of its first use.
        $this->app->bind(SoleClaim::class, static function (Application $app): SoleClaim {
            $config = $app->make(Repository::class);
            // The name is decided now: if the default connection changed halfway, a transaction would end in another one.
            $name = $config->get('sole-claim.connection') ?? $app->make(DatabaseManager::class)->getDefaultConnection();
            $connection = static fn(): Connection => $app->make(DatabaseManager::class)->connection(is_string($name) ? $name : null);

            // As Laravel does, the prefix goes after the schema.
            $table = explode('.', $config->string('sole-claim.table'));
            $table[] = $connection()->getTablePrefix() . array_pop($table);

            return new SoleClaim(
                new SqlConnection(new IlluminateSession($connection, static fn(): mixed => $app->make('db.transactions'))),
                implode('.', $table),
                $app->make(LoggerInterface::class),
                new EventDispatcher($app->make(Dispatcher::class)),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([self::RESOURCES . '/config/sole-claim.php' => $this->app->configPath('sole-claim.php')], 'sole-claim-config');
            // With its own date, so that publishing it again finds it.
            $this->publishes([self::RESOURCES . '/migrations' => $this->app->databasePath('migrations')], 'sole-claim-migrations');
        }
    }
}
