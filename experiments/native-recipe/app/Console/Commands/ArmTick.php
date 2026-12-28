<?php
declare(strict_types=1);
namespace App\Console\Commands;
use App\Arms\Timings;
use App\Jobs\{LibraryPartition, NativePartition};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Cache, DB};
use RuntimeException;
use SoleClaim\{SoleClaim, Source};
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
        if (env('ARM') === 'library') { $this->library(app(SoleClaim::class)); return; }
        $claim = fn () => DB::table('units')->insertOrIgnoreUsing(['unit_key', 'partition_key', 'status'],
            DB::table('source as s')->leftJoin('units as u', 'u.unit_key', '=', 's.unit_key')->whereNull('u.id')
                ->select(['s.unit_key', 's.partition_key'])->selectRaw("'pending'")->orderBy('s.id')->limit(500));
        if ((string) env('ABLATE', '') === 'noclaimlock') { $claim(); }
        else { Cache::lock('claim', Timings::LOCK)->get($claim); }
        $todo = DB::table('units')->where('status', 'pending')->distinct()->orderBy('partition_key')->pluck('partition_key');
        foreach ($todo as $p) { NativePartition::dispatch($p); }
    }
    private function library(SoleClaim $soleClaim): void
    {
        $registration = $soleClaim->register(LibraryPartition::workload(), Source::query('SELECT unit_key, partition_key, id AS sort_key FROM source'));
        if ($registration->invalid !== []) { throw new RuntimeException('Invalid rows.'); }
        foreach ($soleClaim->claimable(LibraryPartition::workload()) as $p) { LibraryPartition::dispatch($p->partition); }
    }
}
