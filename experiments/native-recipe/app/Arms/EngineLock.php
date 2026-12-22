<?php
declare(strict_types=1);
namespace App\Arms;
use Closure;
use Illuminate\Support\Facades\DB;
/** Job middleware: the engine's own session lock. No TTL, no clock; it dies with the connection. */
final class EngineLock
{
    public function __construct(private string $key) {}
    public function handle(object $job, Closure $next): void
    {
        $pg = DB::getDriverName() === 'pgsql';
        $name = DB::getDatabaseName().':'.$this->key;     // GET_LOCK is server-wide: the name carries the database
        $got = $pg ? DB::scalar('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$name]) : DB::scalar('SELECT GET_LOCK(?, 0)', [$name]);
        if (! $got) { return; }
        try { $next($job); }
        finally { $pg ? DB::scalar('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$name]) : DB::scalar('SELECT RELEASE_LOCK(?)', [$name]); }
    }
}
