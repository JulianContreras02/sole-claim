<?php
declare(strict_types=1);
namespace App\Arms;
use Closure;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;
/** Job middleware: symfony/lock PdoStore, a row with TTL decided by the engine clock. */
final class SymfonyRowLock
{
    public function __construct(private string $key, private int $ttl) {}
    public function handle(object $job, Closure $next): void
    {
        $lock = (new LockFactory(new PdoStore(DB::connection()->getPdo(), [], 0.01, $this->ttl)))->createLock($this->key, $this->ttl, false);
        if (! $lock->acquire()) { return; }
        try { $next($job); } finally { $lock->release(); }
    }
}
