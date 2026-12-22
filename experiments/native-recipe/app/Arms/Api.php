<?php
declare(strict_types=1);
namespace App\Arms;
use Illuminate\Support\Facades\Http;
/** The slow third party. It stamps every event with ITS clock, so runs of workers with skewed clocks can be compared. */
final class Api
{
    private static function url(string $path): string { return 'http://127.0.0.1:'.env('API_PORT').$path; }
    /** @param list<string> $keys @return array<string,string> */
    public static function lookup(string $partition, string $run, array $keys): array
    {
        $out = Http::timeout(Timings::HTTP)->withHeaders(['Idempotency-Key' => $partition.':'.md5(implode(',', $keys))])
            ->post(self::url('/lookup'), ['partition' => $partition, 'run' => $run, 'pid' => getmypid(), 'keys' => $keys])
            ->throw()->json();
        // Harness pause point: the first run that finds the token freezes itself with the answer in hand and nothing written yet.
        $token = env('API_LOG').'.freeze';
        if (@rename($token, $token.'.'.getmypid())) { self::event('frozen', $partition, $run); posix_kill(getmypid(), SIGSTOP); }
        return $out;
    }
    /** Harness instrumentation only; not part of any recipe. */
    public static function event(string $type, string $partition, string $run, string $conn = ''): void
    {
        Http::timeout(5)->post(self::url('/event'), ['type' => $type, 'partition' => $partition, 'run' => $run, 'pid' => getmypid(), 'conn' => $conn]);
    }
}
