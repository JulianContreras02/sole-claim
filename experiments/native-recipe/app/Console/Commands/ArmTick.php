<?php
declare(strict_types=1);
namespace App\Console\Commands;
use App\Arms\{Proto, Timings};
use App\Jobs\{NativePartition, ProtoPartition};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Cache, DB};
use Throwable;
final class ArmTick extends Command
{
    protected $signature = 'arm:tick';
    public function handle(): int
    {
        while (true) {
            try { $this->round(); }
            catch (Throwable $e) { file_put_contents((string) env('TICK_ERRORS'), str_replace("\n", ' ', substr($e->getMessage(), 0, 300))."\n", FILE_APPEND | LOCK_EX); }
            usleep(400_000);
        }
    }
    private function round(): void
    {
        $proto = env('ARM') === 'proto';
        if ($proto) { Proto::watchdog(Timings::STALE); }
        $claim = fn () => DB::table('units')->insertOrIgnoreUsing(['unit_key', 'partition_key', 'status'],
            DB::table('source as s')->leftJoin('units as u', 'u.unit_key', '=', 's.unit_key')->whereNull('u.id')
                ->select(['s.unit_key', 's.partition_key'])->selectRaw("'pending'")->orderBy('s.id')->limit(500));
        if ((string) env('ABLATE', '') === 'noclaimlock') { $claim(); }
        elseif ($proto) { $o = bin2hex(random_bytes(8)); if (Proto::acquire('claim', $o, Timings::LOCK)) { try { $claim(); } finally { Proto::release('claim', $o); } } }
        else { Cache::lock('claim', Timings::LOCK)->get($claim); }
        $todo = DB::table('units')->whereIn('status', ['pending', 'failed'])->distinct()->orderBy('partition_key')->pluck('partition_key');
        foreach ($todo as $p) { $proto ? ProtoPartition::dispatch($p) : NativePartition::dispatch($p); }
    }
}
