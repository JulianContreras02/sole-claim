<?php
declare(strict_types=1);
namespace App\Arms;
use Illuminate\Support\Facades\DB;
/** Throw-away prototype of the library's mechanism (engine-clock mutex, owner token, guarded transitions, watchdog). NOT the library. */
final class Proto
{
    public static function now(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'EXTRACT(EPOCH FROM clock_timestamp())' : '(UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1e6)';
    }
    public static function acquire(string $name, string $owner, int $ttl): bool
    {
        DB::table('p_locks')->insertOrIgnore(['name' => $name]);
        $n = self::now();
        return DB::update("UPDATE p_locks SET owner = ?, expires_at = $n + $ttl WHERE name = ? AND (owner IS NULL OR expires_at < $n)", [$owner, $name]) === 1;
    }
    public static function release(string $name, string $owner): void
    {
        DB::update('UPDATE p_locks SET owner = NULL, expires_at = NULL WHERE name = ? AND owner = ?', [$name, $owner]);
    }
    /** @return array<string,int> unit_key => id */
    public static function take(string $partition, string $token, string $jobRef, int $limit): array
    {
        $ids = [];
        foreach (['pending', 'failed'] as $status) {
            if (count($ids) >= $limit) { break; }
            $ids = [...$ids, ...DB::table('units')->where('partition_key', $partition)->where('status', $status)
                ->orderBy('changed_at')->orderBy('id')->limit($limit - count($ids))->pluck('id')->all()];
        }
        if ($ids === []) { return []; }
        DB::table('units')->whereIn('id', $ids)->whereIn('status', ['pending', 'failed'])->update([
            'status' => 'processing', 'last_run' => $token, 'job_ref' => $jobRef, 'attempts' => DB::raw('attempts + 1'), 'changed_at' => DB::raw(self::now())]);
        return DB::table('units')->whereIn('id', $ids)->where('status', 'processing')->where('last_run', $token)->pluck('id', 'unit_key')->all();
    }
    public static function close(int $id, string $token, string $outcome): bool
    {
        return DB::table('units')->where('id', $id)->where('status', 'processing')->where('last_run', $token)
            ->update(['status' => 'done', 'outcome' => $outcome, 'done_by' => $token, 'changed_at' => DB::raw(self::now())]) === 1;
    }
    public static function fail(string $column, string $value): int
    {
        return DB::table('units')->where('status', 'processing')->where($column, $value)->update(['status' => 'failed', 'changed_at' => DB::raw(self::now())]);
    }
    public static function watchdog(int $stale): int
    {
        return DB::table('units')->where('status', 'processing')->whereRaw('changed_at < '.self::now()." - $stale")
            ->update(['status' => 'failed', 'changed_at' => DB::raw(self::now())]);
    }
}
