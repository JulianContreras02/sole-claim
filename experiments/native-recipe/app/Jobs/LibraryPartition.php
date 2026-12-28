<?php
declare(strict_types=1);
namespace App\Jobs;
use App\Arms\{Api, Timings};
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SoleClaim\{SoleClaim, Workload};
/** The same work with sole-claim/sole-claim. No lock and no unique job: two runs may share a partition, never a unit. */
final class LibraryPartition implements ShouldQueue
{
    use Queueable;
    public int $timeout = Timings::JOB;
    public function __construct(public string $partition) { if (env('NO_TIMEOUT')) { $this->timeout = 0; } }
    public static function workload(): Workload
    {
        return new Workload('recipe', chunkSize: Timings::CHUNK, worstChunkSeconds: 2, leaseSeconds: Timings::LOCK);
    }
    public function handle(SoleClaim $soleClaim): void
    {
        $run = (string) Str::uuid();
        $pg = DB::getDriverName() === 'pgsql';
        Api::event('run_start', $this->partition, $run, (string) DB::scalar($pg ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()'));
        try {
            $soleClaim->run(self::workload(), $this->partition, budgetSeconds: 1, work: function (array $units) use ($run): void {
                try {
                    $results = Api::lookup($this->partition, $run, array_column($units, 'key'));
                } catch (ConnectionException|RequestException $e) {
                    // The service is down: one failure is enough, and returning hands the rest back untouched.
                    // Any other error is of this call: nobody knows which unit is to blame, so each will be tried on its own.
                    $down = $e instanceof ConnectionException || $e->response->status() === 503;
                    foreach ($down && env('ABLATE') !== 'blameall' ? [$units[0]] : $units as $unit) { $unit->fail($e); }
                    return;
                }
                foreach ($units as $unit) {
                    // The outcome keeps the run that wrote it, for the harness to compare with the effect.
                    (void) $unit->complete($run, fn () => DB::table('effects')->insert(['unit_key' => $unit->key, 'run' => $run]));
                }
            });
        } finally { Api::event('run_end', $this->partition, $run); }
    }
}
