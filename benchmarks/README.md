# Benchmarks

How fast this package protects, opens, and searches fields with PostgreSQL, MySQL, and MariaDB, how it does inside PHP servers under load, and whether memory stays level. The same field, algorithms, and databases (over TLS) as the [Rust library's benchmarks](https://github.com/pqc-agility/pqc-agility-rust/tree/main/benchmarks), so the numbers compare.

```bash
benchmarks/run.sh                 # the package alone, about 20 minutes; needs Docker (or RUNTIME=nerdctl) and Bash
SOAK=30 WORKERS=8 RATE=60 DATABASES="PostgreSQL 19.0" benchmarks/run.sh   # 30 minutes, memory once a minute
benchmarks/servers.sh             # PHP servers under load, about 40 minutes
benchmarks/memcheck.sh            # the tests and the benchmark under Valgrind, about 15 minutes
```

The scripts use the Rust repository in the `rust` submodule (or `RUST_DIR`) to build the library and start the databases, and only containers whose names start with `pqca-bench`.

## The package alone: `results.csv`

`bench.php`: the same five measurements as the Rust benchmark (shared key: protect, open, search; public-key envelope: protect, open), each for 3 seconds after 0.5 seconds of warm-up, 3 times. Workers are processes forked with `pcntl_fork()`, as PHP-FPM forks its children; each opens its own `Engine` after the fork. The columns: database, language, keys, operation, workers, repetition, operations per second, median, 95% and 99% in microseconds, and the highest resident memory of a worker in KiB.

24 December 2026, version `0.1.0-beta.5` of the library (commit `fbafb04`), PHP 8.6.1 (CLI), on an AMD Ryzen 7 250 (8 cores), Windows 11, with containers in Rancher Desktop sharing 8 virtual CPUs. Compared with the Rust library on the same computer and databases (its `results-beta.5.csv`):

| Workers | Compared with Rust |
| :--- | :--- |
| 1 to 4 | 0 to 14% fewer operations a second (one measurement 24% fewer) |
| 16 to 64 | 4 to 20% fewer |

- **Memory:** 19 to 28 MB per process, level from the first minute.
- PHP's own work per call (building the request, reading the answer) shows only when the 8 CPUs are busy.

## A long run: `soak.csv`

`SOAK=29 WORKERS=8 RATE=60`, PostgreSQL 19.0, at the same time as the Python package's run against the same database: each of 8 processes did 60 rounds a second (protect, search, open, with both results checked), half with each set of algorithms.

- **828,152 correct rounds, no errors** in 29 minutes. Median of a round 2.51 ms; the 99% time between 3.1 and 6.0 ms in every minute.
- **Memory level:** 18.6 to 19.7 MB per process from minute 1 to the end; no growth after minute 5.

## Under Valgrind: `memcheck.sh`

`HandlesTest` (clones, use after close, invented handle numbers, forked children), `EngineTest`, and `BindingTest` (with PostgreSQL), and two seconds of the benchmark with 2 forked workers (each checked), under Valgrind memcheck with `USE_ZEND_ALLOC=0`. `valgrind_check.py` (Rust repository) fails on any invalid read or write, use of freed or uninitialised memory, or bad free in the library, and on memory it definitely loses in the main process.

24 December 2026: **no report at all in the library**, in any process. The other reports are PHP's own (memory it keeps until exit).

## PHP servers under load: `results-servers.csv`

`servers.sh`: one server at a time, each with 4 workers that each keep one `Engine` (and its database connection) open, except PHP-FPM, which opens an `Engine` per request. Every request of `?engine` protects a field and opens it again with PostgreSQL 19.0 over TLS, and checks the value. The load generator [oha](https://github.com/hatoo/oha) 1.17.0 keeps 10 to 500 connections busy for 15 seconds at each level, after 5 seconds of warm-up, 3 times. The server's container may use 4 CPUs, oha's 2. After each level, 50 more requests check every answer.

24 December 2026, version `0.1.0-beta.5` of the library (commit `fbafb04`), on the computer above:

| Server | Workers | Requests a second, 10 connections | Median / 99% ms | Requests a second, 500 connections | Median / 99% ms | Memory of the server |
| :--- | :--- | ---: | ---: | ---: | ---: | ---: |
| Swoole 6.3.2 (PHP 8.5.14) | 4 workers, `Engine` in 4 task workers | 2,727 | 3.3 / 8.1 | 2,778 | 181 / 260 | 240 to 253 MB |
| Workerman 5.2.4 | 4 processes | 2,507 | 3.2 / 10.5 | 2,654 | 181 / 270 | 114 MB |
| AMPHP (amphp/http-server 3.4.10) | 4 server processes, `Engine` in 2 parallel workers each | 2,576 | 3.5 / 10.3 | 2,478 | 190 / 269 | 377 to 404 MB |
| FrankenPHP 1.14.2, worker mode | 4 worker threads | 1,779 | 5.4 / 9.6 | 2,242 | 216 / 323 | 104 to 158 MB |
| PHP-FPM with nginx 1.26.3 | 4 children | 155 | 66 / 89 | 153 | 3,231 / 3,320 | 123 to 126 MB |

PHP 8.6.1 unless noted. All requests answered with 200 and the right value: no errors at any level.

- **Keep the `Engine` open: 15 to 18 times the throughput.** The long-running servers answered 2,200 to 2,800 requests a second, each with two operations; PHP-FPM, which must connect over TLS and read the key on every request, about 150.
- **All four long-running servers do about the same**, because the work is the library's and the database's: 4 workers at about 1.5 ms a request. More workers (and CPUs) raise the ceiling.
- **Beyond the ceiling, requests queue:** from 50 connections on, throughput stays level and the waiting time grows with the queue (a median of 180 to 220 ms at 500 connections). Size the workers, not the connections.
- **AMPHP needs two settings**, both in [the test server](../tests/servers/amphp.php): `withTcpNoDelay()` on the `BindContext` (without it, each answer on a kept-alive connection waited about 40 ms: 215 requests a second instead of 2,372), and a higher `connectionLimitPerIp` (10 by default) behind a proxy or for a load test from one address.
- At 1,000 connections the computer ran short of memory (the load generator and the containers together), so the levels stop at 500, where every server had long reached its ceiling.
- RoadRunner is not measured yet.

The raw reports of oha are kept in `target/bench/oha` of the Rust repository when you run it.

## When something fails: `failures.csv`

`FAILURES=seconds` runs rounds (protect, open, checked) in one process at `RATE` a second (50) and prints once a second the correct and failed rounds and the failure reasons. Run it from the Rust repository, which breaks the database while it runs: `BINDING=php BINDING_DIR=../pqc-agility-php RUNTIME=nerdctl benchmarks/failures.sh` (PostgreSQL 19.0 behind Toxiproxy; the library's timeout 2 s).

24 December 2026: with the database frozen for 10 s, unreachable for 10 s, and holding connections without an answer for 10 s, every failure reached the application as `PqcaException` (its `reason`) with the reason `store_unavailable`, within 3.2 s; the rounds were correct again within 1 s after each fault; memory stayed at 32 to 33 MB. No wrong value. The same faults with the Rust library, and many more: the Rust repository's [benchmarks](https://github.com/pqc-agility/pqc-agility-rust/tree/main/benchmarks).
