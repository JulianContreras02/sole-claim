# Native Laravel recipe under faults

Before writing a library, this experiment asks whether one is needed. It takes a batch job built only with Laravel primitives and breaks it on purpose, with real `queue:work` processes and real `SIGKILL`s.

**Answer: the native recipe keeps the record correct in every scenario below.** Each native variant does fail to finish on time, or runs twice at once, under some faults.

## What is compared

Every variant claims rows from a source table, calls a slow HTTP API for each chunk, and stores the outcome and a local effect in one transaction.

| Arm | Mutual exclusion | Native? |
|---|---|---|
| `cache` | `WithoutOverlapping` on the `database` cache store | yes |
| `engine` | `GET_LOCK()` / `pg_try_advisory_lock()` | yes |
| `symfony` | `symfony/lock` 8.2 `PdoStore` | one package |
| `proto` | throw-away prototype: row lock on the engine clock, `processing` state, watchdog | no |

`proto` is a sketch to compare against, not a finished design.

## Results

2,400 runs: 15 scenarios × 4 arms × 2 engines (MySQL 8.4, PostgreSQL 18) × 20 repetitions. Across all of them: **0 double claims, 0 double effects, 0 lost effects, 0 stale writes accepted.**

Runs with a defect, out of 40 (both engines added up). *Overlap*: two runs of the same partition at once, so the external call may repeat. *Unfinished*: units still pending when the run was cut off at 45 seconds.

| Scenario | `cache` | `engine` | `symfony` | `proto` |
|---|---|---|---|---|
| No fault, `SIGKILL` mid-batch, duplicate delivery, API down, app 5 h behind in time zone, whole app's clock +5 h, queue wiped, four schedulers | 0 | 0 | 0 | 0 |
| One worker's clock +5 h, alive (`skew_host`) | 37 overlap | 0 | 0 | 0 overlap, 32 repeat calls |
| That worker dies holding the lock (`skew_kill`) | 40 unfinished | 0 | 0 | 0 |
| Lock owner's connection is cut (`conn`) | 0 | 40 overlap | 0 | 0 |
| Host vanishes with its connection open (`gone`) | 0 | 40 unfinished | 0 | 0 |
| Pause longer than the lock's TTL (`pause`, `pause_mid`) | 40 overlap | 0 | 40 overlap | 40 overlap |
| One unit always fails (`poison`) | 40 unfinished | 40 unfinished | 40 unfinished | 40 unfinished |

- **`SIGKILL` always repeats the external call** for the chunk in flight, in all four arms. No arm can avoid that.
- In `poison`, *unfinished* means healthy units of the same chunk were held back by the failing one.
- `proto` repeats calls in `skew_host` because its `failed()` hook takes rows away from a run that is still alive. With the hook disabled: 0 of 20.

### Every guard matters

The same `cache` recipe with a single piece removed, 40 runs each:

| Removed | Scenario | Result |
|---|---|---|
| `expireAfter()` | `kill` | 40 unfinished |
| The lock | `dup` | 40 overlap |
| Owner check in the `UPDATE` | `pause_mid` | 40 with a stale write accepted |
| Owner and status checks | `pause_mid` | 40 with a double effect |
| `ORDER BY attempts` | `poison` | the failing unit blocks 59 healthy ones instead of 9 |
| The lock around the claim | `claimrace` | 12 with a deadlock, MySQL only |

## Limits

- **The recorded results come from a harness whose fake API answered one call at a time.** The harness is fixed; the campaign is being repeated and these numbers will be replaced.
- "0 of 40" means no violation was found in 40 runs, not that one is impossible.
- Only the `database` queue and cache drivers were run. Redis and SQS were not.
- Timings are scaled down to seconds. Five hours is the skew tested; the smallest skew that breaks `cache` was not measured.

## Run it

Needs Docker. From this directory:

```bash
docker compose up -d --build --wait
docker compose exec php bash -c 'composer create-project laravel/laravel /app "^13.0" -n && cd /app && composer require symfony/lock:^8.2.1 -n && bash /recipe/harness/install.sh'

# all.sh <repetitions> <parallel> <output> [arms] [scenarios] [engines] [ablation]
docker compose exec php bash /recipe/harness/all.sh 1 4 /app/quick.jsonl "cache engine" "kill skew_kill conn"
docker compose exec php php /recipe/harness/report.php /app/quick.jsonl

docker compose down -v
```

On Git Bash for Windows, run `export MSYS_NO_PATHCONV=1` first.

The full campaign is `all.sh 20 10 /app/full.jsonl` and takes about an hour. Recorded results are in [`results/`](results), one JSON object per run: `full` and `gone` are the 2,400 runs, `abl` the removed guards.
