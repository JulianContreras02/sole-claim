<?php
declare(strict_types=1);
namespace App\Jobs;
use App\Arms\{Api, EngineLock, SymfonyRowLock, Timings};
use Illuminate\Contracts\Queue\{ShouldBeUniqueUntilProcessing, ShouldQueue};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
/**
 * The native recipe. A unit is `pending` until its outcome commits; there is no `processing`
 * state, so a dead worker leaves nothing to clean up and no watchdog is needed.
 */
final class NativePartition implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;
    public int $tries = 1;                 // the tick re-dispatches; the queue never re-runs
    public int $timeout = Timings::JOB;
    public bool $failOnTimeout = true;
    public int $uniqueFor = Timings::UNIQUE_FOR;
    public function __construct(public string $partition) { if (env('NO_TIMEOUT')) { $this->timeout = 0; } }
    public function uniqueId(): string { return $this->partition; }
    /** @return list<object> */
    public function middleware(): array
    {
        $ablate = (string) env('ABLATE', '');
        return match (env('ARM')) {
            'cache' => $ablate === 'nolock' ? [] : [$ablate === 'noexpire'
                ? (new WithoutOverlapping($this->partition))->dontRelease()
                : (new WithoutOverlapping($this->partition))->dontRelease()->expireAfter(Timings::LOCK)],
            'engine' => [new EngineLock($this->partition)],
            'symfony' => [new SymfonyRowLock($this->partition, Timings::LOCK)],
        };
    }
    public function handle(): void
    {
        $run = (string) Str::uuid();
        $pg = DB::getDriverName() === 'pgsql';
        Api::event('run_start', $this->partition, $run, (string) DB::scalar($pg ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()'));
        $ablate = (string) env('ABLATE', '');
        $deadline = hrtime(true) + Timings::BUDGET * 1e9;
        try {
            do {
                $units = DB::table('units')->where('partition_key', $this->partition)->where('status', 'pending')
                    ->when($ablate !== 'noorder', fn ($q) => $q->orderBy('attempts'))->orderBy('id')
                    ->limit(Timings::CHUNK)->pluck('id', 'unit_key');
                if ($units->isEmpty()) { return; }
                DB::table('units')->whereIn('id', $units->values())->where('status', 'pending')
                    ->update(['attempts' => DB::raw('attempts + 1'), 'last_run' => $run]);
                $results = Api::lookup($this->partition, $run, $units->keys()->map(strval(...))->all());
                DB::transaction(function () use ($units, $results, $run, $ablate): void {
                    foreach ($units as $key => $id) {
                        $moved = DB::table('units')->where('id', $id)
                            ->when($ablate !== 'noguard', fn ($q) => $q->where('status', 'pending'))
                            ->when(! in_array($ablate, ['noguard', 'notoken'], true), fn ($q) => $q->where('last_run', $run))
                            ->update(['status' => 'done', 'outcome' => $results[$key], 'done_by' => $run]);
                        if ($moved === 1) { DB::table('effects')->insert(['unit_key' => $key, 'run' => $run]); }
                    }
                }, attempts: 3);
            } while (hrtime(true) < $deadline);
        } finally { Api::event('run_end', $this->partition, $run); }
    }
}
