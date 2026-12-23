# Does this need a library? Laravel's own tools under faults

A batch job built with nothing but Laravel ([63 lines](app/Jobs/NativePartition.php)) is killed, paused, delivered twice and run with a wrong clock, using real `queue:work` processes and real `SIGKILL`s, on MySQL 8.4 and PostgreSQL 18.

**It never wrote a wrong record.** In 2,400 runs: 0 units claimed twice, 0 outcomes stored twice, 0 lost, 0 late writes accepted. You do not need a library to avoid duplicates.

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

The same recipe with three different locks, and one design that is not native:

| Arm | Lock on the partition |
|---|---|
| `cache` | `WithoutOverlapping` on the `database` cache store |
| `engine` | `GET_LOCK()` / `pg_try_advisory_lock()` |
| `symfony` | `symfony/lock` 8.2 `PdoStore` (one extra package) |
| `proto` | Our first library design: own row lock, `processing` state, watchdog |

`proto` did not beat the recipe, and in one row it did worse, so it was dropped. It stays here because the numbers are why.

## Results

15 scenarios × 4 arms × 2 engines × 20 repetitions.

Eight scenarios finished in every arm with no two runs on the same partition: no fault (`base`), `SIGKILL` mid-batch (`kill`), the same job delivered twice (`dup`), API down (`down`), application and database in time zones five hours apart (`tz`), every application process with its clock five hours ahead (`skew_app`), queue table wiped (`lost`), four schedulers at once (`claimrace`). `tz`, `skew_app` and `lost` also kill the worker.

The other seven are below. Each cell counts runs out of 40, both engines added up. The record was correct in all of them.

- *Overlap*: two runs held the same partition at the same time.
- *Repeat*: at least one unit was sent to the API more than once.
- *Unfinished*: units were still pending when the harness stopped the run at 45 seconds.

| Scenario | `cache` | `engine` | `symfony` | `proto` |
|---|---|---|---|---|
| One worker's clock is 5 h ahead (`skew_host`) | 37 overlap, 32 repeat | 0 | 0 | 36 repeat |
| That worker dies holding the lock (`skew_kill`) | **40 unfinished** | 40 repeat | 40 repeat | 40 repeat |
| The database connection of the lock's owner is cut (`conn`) | 0 | 40 overlap, 11 repeat | 0 | 0 |
| A worker freezes for good, connection open (`gone`) | 40 repeat | **40 unfinished** | 40 repeat | 40 repeat |
| A worker freezes longer than the lock lives (`pause`) | 40 overlap, 40 repeat | 2 overlap, 40 repeat | 40 overlap, 40 repeat | 40 overlap, 40 repeat |
| Same, waking up while another run is calling the API (`pause_mid`) | 40 overlap, 40 repeat | 0 | 40 overlap, 40 repeat | 40 overlap, 40 repeat |
| One unit always fails (`poison`) | 40 unfinished | 40 unfinished | 40 unfinished | 40 unfinished |

- **A repeated call is the normal price of a crash.** When a worker dies mid-call nobody knows whether the API acted, so the next run asks again: 40 of 40 in `kill`, in every arm. Send an idempotency key.
- In `gone`, `report.php` also shows an overlap. The harness counts the frozen process as a run that never ended.
- In `poison`, *unfinished* means healthy units: the failing one holds back the 9 that share its chunk.
- `proto` repeats calls in `skew_host` because its `failed()` hook takes rows away from a run that is still alive. With the hook disabled: 0 of 40.

### How wrong must the clock be?

Five hours is an exaggeration, so the two clock scenarios were repeated with smaller skews: 480 more runs, 40 per cell. The lock lives 6 seconds. *Recovery* is the median time from the worker's death to the last unit stored.

| One worker's clock is ahead by | `cache`, alive | `cache`, dies: recovery | `symfony`, alive | `symfony`, dies: recovery |
|---|---|---|---|---|
| 3 s | 1 overlap, 0 repeat | 11.4 s | 0 | 9.4 s |
| 10 s | 39 overlap, 34 repeat | 18.4 s | 0 | 9.6 s |
| 30 s | 37 overlap, 34 repeat | 38.7 s | 0 | 9.3 s |

The trouble starts when the skew approaches the lock's lifetime: the fast worker sees a live lock as expired. If it dies, its lock stays held for as long as its clock was ahead. `symfony/lock` asks the database for the time, so the skew does not matter.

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

## Limits

- "0 of 40" means no violation was found in 40 runs. A real rate of up to 7 % would still fit.
- Only the `database` queue and cache drivers were run. Redis and SQS were not.
- Timings are scaled down to seconds. The lock lives 6 seconds here ([`Timings.php`](app/Arms/Timings.php)), so a five-hour skew is 3,000 times its lifetime. With a longer lock, the skew that matters grows with it.
- A worker whose clock is *behind* was not tested. With the `database` queue it never sees a job, because the driver compares `available_at` with the worker's own clock.
- The `Idempotency-Key` is computed per chunk, not per unit. If a retry groups the units differently, the key changes.

## Run it

Needs Docker. From this directory:

```bash
docker compose up -d --build --wait
docker compose exec php bash -c 'composer create-project laravel/laravel /app "^13.0" -n && cd /app && composer require symfony/lock:^8.2.1 -n && bash /recipe/harness/install.sh'

# all.sh <repetitions> <parallel> <output> [arms] [scenarios] [engines] [ablation]
# an ablation such as ahead10s sets the clock skew instead
docker compose exec php bash /recipe/harness/all.sh 1 4 /app/quick.jsonl "cache engine" "kill skew_kill conn"
docker compose exec php php /recipe/harness/report.php /app/quick.jsonl

docker compose down -v
```

On Git Bash for Windows, run `export MSYS_NO_PATHCONV=1` first.

That quick run is 12 executions. Expect `unfin 1` only in `skew_kill` with `cache`, `overlap 1` only in `conn` with `engine`, and zeros in `dupcl`, `2xeff`, `loseff` and `stale` everywhere:

```text
scenario           arm      engine    n  fault  unfin  dupcl  2xeff loseff  stale overlap  2xcall  tickE recovery p50/max
kill               engine   pgsql     1      1      0      0      0      0      0       0       1      0      5.4 / 5.4
kill               cache    pgsql     1      1      0      0      0      0      0       0       1      0      8.2 / 8.2
skew_kill          engine   pgsql     1      1      0      0      0      0      0       0       1      0      5.3 / 5.3
skew_kill          cache    pgsql     1      1      1      0      0      0      0       0       0      0    44.7 / 44.7
conn               cache    pgsql     1      1      0      0      0      0      0       0       0      0      5.6 / 5.6
conn               engine   pgsql     1      1      0      0      0      0      0       1       1      0      4.0 / 4.0
```

The full campaign is `all.sh 20 10 /app/full.jsonl` and takes about an hour. Recorded results are in [`results/`](results), one JSON object per run: `full` holds the 2,400 runs, `skew` the 480 with smaller clock skews, `abl` the 240 with a guard removed, and `proto-no-hook` the 40 of the prototype without its hook.
