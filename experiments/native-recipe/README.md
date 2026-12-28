# Does this need a library? Laravel's own tools under faults, and the library too

A batch job built with nothing but Laravel ([63 lines](app/Jobs/NativePartition.php)) is killed, paused, delivered twice and run with a wrong clock, using real `queue:work` processes and real `SIGKILL`s, on MySQL 8.4 and PostgreSQL 18.

**It never wrote a wrong record.** In 1,800 runs: 0 units claimed twice, 0 outcomes stored twice, 0 lost, 0 late writes accepted. You do not need a library to avoid duplicates.

What does go wrong is narrower. Depending on the lock you pick, some faults let two runs work on the same partition at once, or stop progress for longer than we waited.

## The recipe

1. A scheduler claims new rows with `INSERT … SELECT` under a unique key, inside a short lock.
2. It dispatches one job per partition. `tries = 1`: the scheduler re-dispatches, the queue never retries.
3. The job takes a lock on its partition, with an expiry.
4. It reads pending units, least-attempted first, and stamps them with this run's id.
5. It calls a slow HTTP API for the chunk.
6. In one transaction it stores each outcome only `WHERE status = 'pending' AND last_run = <this run>`, and writes the local effect only if that update changed a row.

There is no `processing` state, so a dead worker leaves nothing to clean up.

## What is compared

The same recipe with three different locks, and the same job written with the library ([44 lines](app/Jobs/LibraryPartition.php)):

| Arm | How it keeps two workers off the same unit |
|---|---|
| `cache` | Lock on the partition: `WithoutOverlapping` on the `database` cache store |
| `engine` | Lock on the partition: `GET_LOCK()` / `pg_try_advisory_lock()` |
| `symfony` | Lock on the partition: `symfony/lock` 8.2 `PdoStore` (one extra package) |
| `library` | `sole-claim/sole-claim`: no lock on the partition. Each unit is lent for a time that the database counts |

## Results

15 scenarios × 4 arms × 2 engines × 20 repetitions. The record was correct in all 2,400 runs.

Each cell counts runs out of 40, both engines added up.

- *Unfinished*: healthy units were still pending when the harness stopped the run at 45 seconds.
- *Repeat*: at least one unit was sent to the API more than once.

| Scenario | `cache` | `engine` | `symfony` | `library` |
|---|---|---|---|---|
| One unit always fails (`poison`) | **40 unfinished** | **40 unfinished** | **40 unfinished** | 0 |
| A worker whose clock is 5 h ahead dies (`skew_kill`) | **40 unfinished** | 40 repeat | 40 repeat | 40 repeat |
| A worker freezes for good, connection open (`gone`) | 40 repeat | **40 unfinished** | 40 repeat | 40 repeat |
| That clock again, but the worker lives (`skew_host`) | 32 repeat | 0 | 0 | 0 |
| The database connection of the job is cut (`conn`) | 0 | 11 repeat | 0 | 0 |
| A worker freezes longer than its lock or lease lives (`pause`) | 40 repeat | 40 repeat | 40 repeat | 40 repeat |
| Same, waking up while another run is calling the API (`pause_mid`) | 40 repeat | 0 | 40 repeat | 40 repeat |

The other eight finished in every arm: no fault (`base`), `SIGKILL` mid-batch (`kill`), the same job delivered twice (`dup`), API down (`down`), application and database in time zones five hours apart (`tz`), every application process with its clock five hours ahead (`skew_app`), queue table wiped (`lost`), four schedulers at once (`claimrace`). `tz`, `skew_app` and `lost` also kill the worker.

- **A repeated call is the normal price of a crash.** When a worker dies mid-call nobody knows whether the API acted, so the next run asks again: 40 of 40 in `kill`, in every arm, the library included. Send an idempotency key.
- In `poison`, the failing unit holds back the 9 that share its chunk. The library lends the units that failed in smaller and smaller chunks until the bad one is alone.
- `report.php` also counts *overlap*, two runs on one partition at the same time. For the recipes it is a fault: it is what their lock is there to prevent. The library allows it, with different units in each run.

### Which one is faster?

Median seconds from the fault to the last unit stored; without a fault, from start to end.

| Scenario | `cache` | `engine` | `symfony` | `library` |
|---|---|---|---|---|
| No fault (`base`) | 5.2 | 5.2 | 5.2 | **4.2** |
| Worker killed (`kill`) | 8.5 | **4.9** | 9.5 | 7.2 |
| Connection cut (`conn`) | 5.5 | 3.7 | 10.0 | **3.0** |
| API down for 5 s (`down`) | 10.2 | **10.1** | 10.2 | 11.7 |

- After a `SIGKILL`, the engine drops its own lock at once. The others wait 6 seconds for the lock or the lease to expire.
- After an outage, the library is slower: the units that failed come back in small chunks, and it cannot know that they were innocent.
- That gets worse if the job blames every unit of the chunk for the outage: 20.9 s. When the service is down, fail one unit and return, or let the exception out.

### How wrong must the clock be?

Five hours is an exaggeration, so the two clock scenarios were repeated with smaller skews: 720 more runs, 40 per cell. The lock and the lease live 6 seconds. *Recovery* is the median time from the worker's death to the last unit stored.

| One worker's clock is ahead by | `cache`, alive | `cache`, dies: recovery | `symfony`, alive | `symfony`, dies: recovery | `library`, alive | `library`, dies: recovery |
|---|---|---|---|---|---|---|
| 3 s | 0 repeat | 11.4 s | 0 | 9.4 s | 0 | 7.2 s |
| 10 s | 34 repeat | 18.4 s | 0 | 9.6 s | 0 | 7.2 s |
| 30 s | 34 repeat | 38.7 s | 0 | 9.3 s | 0 | 7.2 s |

The trouble starts when the skew approaches the lock's lifetime: the fast worker sees a live lock as expired. If it dies, its lock stays held for as long as its clock was ahead. `symfony/lock` and the library ask the database for the time, so the skew does not matter.

### Remove one guard and it breaks

The `cache` recipe with a single piece removed, 40 runs each:

| Removed | Fault | Result |
|---|---|---|
| The lock's expiry | Worker killed | 40 unfinished |
| The lock | Job delivered twice | 40 overlap; 5 never finished (see below) |
| `last_run = ?` in the update | Worker paused mid-call | 40 with a late write accepted |
| `last_run = ?` and `status = 'pending'` | Worker paused mid-call | 40 with the effect applied twice |
| `ORDER BY attempts` | One unit always fails | 40 unfinished: it blocks 59 healthy units instead of 9 |
| The lock around the claim | Four schedulers at once | 12 of 20 deadlocked on MySQL, 0 of 20 on PostgreSQL; the next round recovered |

The five that never finished are all on PostgreSQL. Two runs kept taking the same ten units from each other: each one invalidated the other's stamp, both writes were refused, and both tried again until the 45 seconds ran out. The record stayed correct and nothing advanced.

## What this means

- One Laravel application, hosts with synchronized clocks and someone who will maintain these guards: use the recipe. With `symfony/lock` instead of the cache lock, the wrong clock stops mattering too.
- The recipe is correct but easy to break, and nothing warns you when a guard goes missing.
- What the library adds in these runs is that it was the only arm to finish everywhere, and that the guards are not yours to maintain. With `symfony/lock`, the only scenario where it made that difference is `poison`.

## Limits

- "0 of 40" means no violation was found in 40 runs. A real rate of up to 7 % would still fit.
- Only the `database` queue and cache drivers were run. Redis and SQS were not.
- The library was run six days after the recipes, on the same machine and with the same harness.
- Timings are scaled down to seconds. The lock lives 6 seconds here ([`Timings.php`](app/Arms/Timings.php)), so a five-hour skew is 3,000 times its lifetime. With a longer lock, the skew that matters grows with it.
- A worker whose clock is *behind* was not tested. With the `database` queue it never sees a job, because the driver compares `available_at` with the worker's own clock.
- The `Idempotency-Key` is computed per chunk in every arm, because one call carries the whole chunk. If a retry groups the units differently, the key changes. The library gives a stable key per unit, which this API does not take.

## Run it

Needs Docker. From this directory:

```bash
docker compose up -d --build --wait
docker compose exec php bash -c 'composer create-project laravel/laravel /app "^13.0" -n && cd /app && composer require symfony/lock:^8.2.1 -n && bash /recipe/harness/install.sh'

# all.sh <repetitions> <parallel> <output> [arms] [scenarios] [engines] [ablation]
# an ablation such as ahead10s sets the clock skew instead
docker compose exec php bash /recipe/harness/all.sh 1 4 /app/quick.jsonl "cache engine library" "kill skew_kill conn"
docker compose exec php php /recipe/harness/report.php /app/quick.jsonl

docker compose down -v
```

On Git Bash for Windows, run `export MSYS_NO_PATHCONV=1` first.

That quick run is 18 executions and takes about a minute and a half. Expect `unfin 1` only in `skew_kill` with `cache`, `overlap 1` only in `conn` with `engine` and in every row of `library`, and zeros in `dupcl`, `2xeff`, `loseff` and `stale` everywhere. On PostgreSQL:

```text
scenario           arm      engine    n  fault  unfin  dupcl  2xeff loseff  stale overlap  2xcall  tickE recovery p50/max
kill               engine   pgsql     1      1      0      0      0      0      0       0       1      0      4.8 / 4.8
kill               library  pgsql     1      1      0      0      0      0      0       1       1      0      6.9 / 6.9
kill               cache    pgsql     1      1      0      0      0      0      0       0       1      0      8.6 / 8.6
skew_kill          engine   pgsql     1      1      0      0      0      0      0       0       1      0      4.9 / 4.9
skew_kill          library  pgsql     1      1      0      0      0      0      0       1       1      0      7.3 / 7.3
skew_kill          cache    pgsql     1      1      1      0      0      0      0       0       0      0    44.7 / 44.7
conn               engine   pgsql     1      1      0      0      0      0      0       1       0      0      3.6 / 3.6
conn               cache    pgsql     1      1      0      0      0      0      0       0       0      0      5.6 / 5.6
conn               library  pgsql     1      1      0      0      0      0      0       1       0      0      3.0 / 3.0
```

The full campaign is `all.sh 20 10 /app/full.jsonl` and takes about an hour. Recorded results are in [`results/`](results), one JSON object per run: `full` holds the 2,400 runs, `skew` the 720 with smaller clock skews, and `abl` the 240 with a guard removed plus the 40 of the library blaming every unit for the outage (`blameall`).
