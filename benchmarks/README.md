# Benchmarks

L2-focused benchmarks for generated Archetype mappers.

## Usage

The benchmark script loads repo `.env` automatically, so Laradock defaults from this repository work out of the box.

Typical run from Laradock `workspace`:

```bash
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && php -d xdebug.mode=off benchmarks/bench-l2.php"
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && php -d xdebug.mode=off benchmarks/bench-l2-doctrine.php"
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && php -d xdebug.mode=off benchmarks/bench-l2-compare.php"
```

Record/check a baseline:

```bash
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && php -d xdebug.mode=off benchmarks/perf-l2-guard.php --record"
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && php -d xdebug.mode=off benchmarks/perf-l2-guard.php"
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && php -d xdebug.mode=off benchmarks/perf-l2-guard.php --smoke"
```

## What it measures

`benchmarks/bench-l2.php` runs DB-backed scenarios on a generated mapper against a real L2 backend:

- `hot-db` - hot-key reads without L2
- `hot-array` / `hot-redis` / `hot-memcached` - steady-state hot-key reads with warm L2
- `mixed-array` / `mixed-redis` / `mixed-memcached` - mixed read/write churn with periodic updates on the same key
- `collection-db` - large collection read-scan without L2 collection cache
- `collection-array` / `collection-redis` / `collection-memcached` - the same collection read-scan with cached relation rows

The script prints both timing and runtime counters:

- DB calls: `selects/updates/inserts/deletes`
- cache activity: `hits/misses/puts/evictions/regionEvictions`

This makes it easy to see not only "how fast", but also "why".

`benchmarks/bench-l2-doctrine.php` runs the same `hot-key` / `mixed-churn` workload on Doctrine ORM second-level cache with `READ_WRITE` entity caching. `benchmarks/bench-l2-compare.php` just runs both scripts back to back so you can compare under the same env knobs.

## Environment

Database:

- `BENCH_DB=pg|mysql` (default `pg`)
- `BENCH_PG_HOST`, `BENCH_PG_PORT`, `BENCH_PG_DB`, `BENCH_PG_USER`, `BENCH_PG_PASS`, `BENCH_PG_SSLMODE`
- `BENCH_MYSQL_HOST`, `BENCH_MYSQL_PORT`, `BENCH_MYSQL_DB`, `BENCH_MYSQL_USER`, `BENCH_MYSQL_PASS`, `BENCH_MYSQL_SOCKET`, `BENCH_MYSQL_CHARSET`

L2 backends:

- `BENCH_L2_BACKENDS=array,redis,memcached`
- `BENCH_REDIS_HOST`, `BENCH_REDIS_PORT`, `BENCH_REDIS_PASS`
- `BENCH_MEMCACHED_HOST`, `BENCH_MEMCACHED_PORT`

Workload:

- `BENCH_ITER` (default `2000`)
- `BENCH_WARMUP` (default `50`)
- `BENCH_SEED` (default `1`)
- `BENCH_L2_TTL` (default `300`)
- `BENCH_L2_WRITE_EVERY` (default `10`)
- `BENCH_L2_COLLECTION_SIZE` (default `200`)

Perf guard:

- `PERF_BASELINE` (default `benchmarks/l2-perf-baseline.json`)
- `PERF_MAX_INCREASE_PCT` (default `20`)
- `PERF_MAX_CPU_INCREASE_PCT` (default = `PERF_MAX_INCREASE_PCT`)
- `PERF_MAX_MEM_INCREASE_PCT` (default = `PERF_MAX_INCREASE_PCT`)
- `PERF_MAX_MEM_KB` (absolute cap when baseline peak is `0`; default `-1`)
- `PERF_LABELS=hot-array,mixed-redis`
- `PERF_IGNORE=hot-db`
- `PERF_SMOKE=1` or `--smoke` to run deterministic counter-based smoke checks instead of baseline regression compare
- `BENCH_PHP_OPTS` extra PHP CLI options for `bench-l2-compare.php` child runs (default `-d xdebug.mode=off`)

## Notes

- The script creates and drops `archetype_l2_bench_users`.
- The script also creates and drops `archetype_l2_bench_posts` / `archetype_l2_bench_comments` for the collection lane.
- Cache warmup happens before measured iterations; cache/DB counters are reset after warmup so reported stats match the measured phase.
- Each iteration creates a fresh generated mapper instance, so the benchmark approximates cross-request hot-key behavior instead of being hidden by L1 reuse.
- `perf-l2-guard.php` compares `perMs`, `cpuMs` and `peakKb` against a recorded baseline.
- `perf-l2-guard.php --smoke` validates semantic expectations from benchmark counters instead of host-specific latency: hot L2 lanes must avoid DB reads, mixed lanes must do updates + cache puts, collection lanes must show measured-phase collection cache hits without cache misses.
- Doctrine `READ_WRITE` uses Doctrine's built-in `FileLockRegion` on top of the selected PSR-6 backend, so its lock path is part of the measured cost.
- `Cycle ORM` is not included in `bench-l2-compare.php`: the installed version under `archetype-examples` exposes query/compiler cache, but not a comparable entity/query second-level cache surface.
- GitHub Actions runs this smoke guard automatically in the `L2 Bench Smoke` job against Postgres + Redis + Memcached, and separately smoke-runs the Doctrine compare lane with the `array` backend.
