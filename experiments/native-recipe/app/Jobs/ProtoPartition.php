<?php
declare(strict_types=1);
namespace App\Jobs;
use App\Arms\{Api, Proto, Timings};
use Illuminate\Contracts\Queue\{ShouldBeUniqueUntilProcessing, ShouldQueue};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
final class ProtoPartition implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;
    public int $tries = 1;
    public int $timeout = Timings::JOB;
    public bool $failOnTimeout = true;
    public int $uniqueFor = Timings::UNIQUE_FOR;
    public string $jobRef;
    public function __construct(public string $partition) { $this->jobRef = (string) Str::uuid(); if (env('NO_TIMEOUT')) { $this->timeout = 0; } }
    public function uniqueId(): string { return $this->partition; }
    public function handle(): void
    {
        $token = (string) Str::uuid();
        if (! Proto::acquire($this->partition, $token, Timings::LOCK)) { return; }
        $pg = DB::getDriverName() === 'pgsql';
        Api::event('run_start', $this->partition, $token, (string) DB::scalar($pg ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()'));
        $deadline = hrtime(true) + Timings::BUDGET * 1e9;
        try {
            do {
                $units = Proto::take($this->partition, $token, $this->jobRef, Timings::CHUNK);
                if ($units === []) { return; }
                $results = Api::lookup($this->partition, $token, array_map(strval(...), array_keys($units)));
                DB::transaction(function () use ($units, $results, $token): void {
                    foreach ($units as $key => $id) {
                        if (Proto::close($id, $token, $results[$key])) { DB::table('effects')->insert(['unit_key' => $key, 'run' => $token]); }
                    }
                }, attempts: 3);
            } while (hrtime(true) < $deadline);
        } catch (Throwable $e) { Proto::fail('last_run', $token); throw $e; }
        finally { Api::event('run_end', $this->partition, $token); Proto::release($this->partition, $token); }
    }
    public function failed(?Throwable $e): void { Proto::fail('job_ref', $this->jobRef); }
}
