<?php
declare(strict_types=1);
namespace App\Arms;
/** Same chain for every arm: B + G < J < L < R, L < S (seconds). */
final class Timings
{
    public const float BUDGET = 2.0;
    public const float HTTP = 1.5;
    public const int JOB = 4;
    public const int LOCK = 6;
    public const int RETRY_AFTER = 8;
    public const int STALE = 9;
    public const int UNIQUE_FOR = 12;
    public const int CHUNK = 10;
}
