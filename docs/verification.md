# Initial verification

The reviewed core is `componenta/lock` commit `066640622ee2e6ff654a8a63956c4af46bdd8613`. The native runner uses its actual source, not a replacement interface. Development environment: PHP 8.4.24 NTS, Linux 64-bit, system Lua 5.4 via Python ctypes. No Composer, phpredis, Redis server or network access from the shell.

- Core: `php tests/run.php` — 34/34; `php tests/fork.php` — 8/8; `php tests/fencing-model.php` — 100,000 operations, 163,793 comparisons, zero mismatches.
- Adapter: `COMPONENTA_LOCK_SRC=/mnt/data/lock/src php tests/run.php` — 10/10 PHP boundary cases with a controlled script-executor double. First native RED was the missing manager class, then GREEN after implementation. Remaining cases are follow-up verification, not claimed as historical REDs. These checks cover response classification, ownership lifecycle, exact keys, invalid input, no automatic replay and waiter behavior; they do not prove Redis-side mutual exclusion or driver behavior.
- `COMPONENTA_LOCK_SRC=/mnt/data/lock/src php tests/fork.php` — 2/2 process-isolation cases with a controlled executor.
- `python3 tools/run-lua-model.py` — actual transition script executed in Lua 5.4 against a minimal Redis command model. 100,000 seeded operations and 101,050 comparisons including literal boundaries, capacity, stale owners, duplicate identity and injected post-write failure. Zero mismatches. This is not Redis's Lua 5.1 runtime or a real Redis server test.
- All PHP source/test/tool files pass `php -l`. Both Composer manifests parse as JSON; the development manifest generator ran successfully. Composer resolution was not run.

Real Redis integration code is supplied but **not run**: separate connections, stale mutation after reacquisition, independent shared expiry, capacity, pipeline rejection and six independently started workers performing 600 protected increments. No actual concurrency, driver fault injection, Redis 7/8 compatibility, persistence/failover or performance claim is made. Pest, PHPStan, coverage, mutation and PHP 8.5 remain unverified. Do not certify a stable release on model results alone.

## Transport preflight audit

Read phpredis 6.2.0 `redis.c`, `library.c`, `redis_commands.c` and PHP 8.4.24 `main/php_network.h`. Timeout getters can open a disconnected socket; fractional microseconds can truncate to zero, and `php_tvtoto` returns an infinite poll timeout for overflowing seconds. The transport checks readiness before the getters, guards validation against overlapping calls, checks process/connection again before dispatch and restricts both timeouts to 0.001–2,147,482 seconds.

`COMPONENTA_LOCK_SRC=/tmp/lock-audit/core/src php -n tests/transport-model.php`: observed RED for acceptance of a disconnected driver double on the original code; after the fix five diagnostic groups passed (disconnected preflight, mode/retries, timeout boundaries, repeated validation, no replay after failure). Source and diagnostic passed `php -l`. The locally reconstructed original transport and core exception/interface files matched Git blob hashes. This is a controlled driver double, not runtime evidence about the native extension. Real Redis, phpredis, Composer and PHPStan remain unavailable locally.
