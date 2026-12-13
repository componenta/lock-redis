# Componenta Lock — Redis adapter

Atomic shared and exclusive renewable leases for PHP 8.4+ (64-bit) and Redis 7.0+. Implements `Componenta\Lock\LeaseManagerInterface`, including `LockWaiter` compatibility. The core package remains independent of Redis. The transport is supplied by `componenta/redis`. Its optional PhpRedisExecutor supports phpredis 6.1+ within 6.x. Custom transports must implement `Componenta\Redis\RedisScriptExecutorInterface` and satisfy the single-primary, integer reply and no-replay contract.

The [shared Redis migration CI matrix](https://github.com/componenta/lock-redis/actions/runs/48967259058) passed all six combinations of PHP 8.4/8.5 and Redis 7.0/7.4/8.4. See the [verification record](docs/verification.md) for tested behavior and remaining gates. [Русский обзор](README.ru.md).

## Usage

```php
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

// Dedicated nonpersistent connection to the sole authoritative primary.
$redis = new Redis();
if (!$redis->connect('127.0.0.1', 6379, 1.0, null, 0, 1.0)
    || !$redis->setOption(Redis::OPT_MAX_RETRIES, 0)) {
    throw new RuntimeException('Cannot configure Redis');
}
$manager = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($redis)), 'orders');
$lease = (new LockWaiter())->acquireLeaseWithin(
    $manager, 'order:42', ttlMilliseconds: 5_000, waitMilliseconds: 200,
    mode: LockMode::Exclusive,
);
if ($lease !== null) {
    try {
        // Use the protected resource with the application's own safety checks.
        // Renew explicitly when needed; no background renewal is supplied.
    } finally {
        $lease->release();
    }
}
```

The caller supplies credentials/TLS/selected database where necessary. Do not share, pool, reconfigure or reuse this connection for other commands, pipelines, transactions or subscription mode while the executor is live. Configure connection and read timeouts in the finite range 0.001–2,147,482 seconds and zero command retries. The shared executor rejects disconnected clients, non-atomic modes and nonzero retry configuration before consulting phpredis getters that may open a connection. It repeats validation before dispatch. The timeout bounds avoid truncation to zero and PHP's signed millisecond poll overflow; actual timing remains platform-dependent. Exclusive use and nonpersistent construction remain caller responsibilities. It uses raw `EVAL` (no client key prefix or serialization transformations) and never retries or follows redirects. The shared native transport also checks the consumed receive-byte delta against the canonical RESP integer frame length: phpredis can otherwise return an integer from a line truncated before CRLF. This assumes a dedicated connection to a trusted Redis server; it is not validation of arbitrary malicious RESP bytes. A failed or malformed transport response makes that executor unusable; discard it and its dedicated connection. Connection timeouts are not a hard end-to-end deadline. Construct new clients/managers after fork; close live connections before forking. Concurrent fibers and asynchronous signal-handler interference are unsupported. No network socket, authentication or TLS implementation is duplicated.

After the first successful load, managers in the same PHP execution reuse the
packaged Lua script. Restart long-running workers when deploying a new package
version; constructing another manager in the same execution does not reload it.

### Using Predis

With `predis/predis:^3.8` installed, supply the shared `PredisExecutor` through
the same script bridge:

```php
$executor = new Componenta\Redis\Transport\PredisExecutor([
    'host' => '127.0.0.1',
    'port' => 6379,
    'timeout' => 1.0,
    'read_write_timeout' => 1.0,
]);
$manager = new RedisLeaseManager(new RedisScriptExecutor($executor), 'orders');
```

This executor owns its connection. Call `$executor->close()` after finishing
all leases and manager operations. Predis and native managers using the same
primary, database and namespace share the same lease state; the deployment
requirements below apply to both transports.

## Contract

- Both shared and exclusive modes are supported. Independent clients using the same primary, database and namespace coordinate on exact keys. Multiple shared owners coexist; an exclusive owner is alone. A lease is not reentrant and cannot be upgraded.
- Keys contain 1–512 exact bytes without ASCII control characters. The physical key is `componenta:lock:v1:<namespace>:<hex-key>`, where the namespace consists of 1–64 ASCII letters, digits, dots, underscores or hyphens. Encoding is injective for accepted keys; it is not confidentiality. Do not use secrets as keys.
- TTL is a positive integer in **1–604,800,000 ms (7 days)**. Each lease has a random 256-bit owner identity, not a fencing token. At most 1,024 concurrent shared owners per key. Capacity raises `CapacityException`; `null` means confirmed contention only.
- Acquisition, inspection, renewal and conditional release execute as single-key Lua transitions. Redis `TIME` supplies the clock. Each member's absolute expiry is a millisecond integer; expiry is inclusive, renewal replaces the TTL from the server-side renewal instant, and expired owners cannot renew or release successors. Server-side clock quantization is one millisecond. A response can arrive after the lease expires: `isHeld()` is a snapshot, not proof of future validity.
- Each sorted set represents one logical key; expired members are pruned on acquisition and the whole key expires at the latest stored deadline after acquisition/renewal. Removing the last member removes the key. An early release need not shorten the remaining key TTL. Per-key size bounds pruning work. A duplicate stored owner identity is rejected as indeterminate, not reported as contention. Identity uniqueness is probabilistic; transparent command replay is unsupported.
- `release()` returns true only for confirmed release of this acquisition. Confirmed ownership loss is terminal locally. A handle cannot be cloned, serialized or used after fork. Dropping it does not send network I/O; the TTL is the fallback.
- If a requested mutation definitely did not apply, throw `LockException` (including capacity/invalid-state errors as appropriate). Network failure or unexpected replies after a possible mutation raise `IndeterminateLockException`. Redis scripts execute atomically relative to other clients but do not roll back earlier writes on a runtime error; errors after possible writes are therefore indeterminate. An uncertain acquisition can leave an orphan lease. Redis 7 ACL preflight checks grant/renewal write and post-write expiry permissions before granting or changing the requested owner's score. Acquisitions additionally require ZREM permission. A known preflight denial raises LockException without applying the requested grant or renewal. Unexpected post-write failures attempt to remove only the new member or restore only the renewing owner's prior score, then still report an indeterminate outcome. Compensation is best-effort: if it fails, a fresh key may remain without a physical TTL until a subsequent acquisition prunes and repairs it. Its logical deadline still bounds ownership under the declared clock and keyspace assumptions; monitor such failures and arrange safe cleanup with all writers quiescent. An uncertain renewal/release permanently invalidates that handle for further operations; do not continue protected work. Read errors do not establish ownership loss. Never retry an uncertain mutation automatically.

## Required deployment model

Use one authoritative, non-evicting Redis primary for the entire coordination domain. Reserve the keyspace exclusively for this adapter; no other writes, TTL changes, eviction, flush, reset, restore or key migration while leases may remain live. Use a stable server wall clock (no discontinuous steps or rollback); client clock is not the lease authority. Redis crashes/restarts and failover must not expose a primary that has lost live grants while old clients can still act. If that cannot be guaranteed, stop protected work and coordinate a safe restart before allowing new acquisitions. Redis asynchronous replication, automatic failover, Cluster, Sentinel, Redlock and fencing are **not supported** by this adapter. Redis-only leases are insufficient to prevent a delayed or paused owner from modifying an independent protected resource. Use atomic resource-side conditions or a separately durable fencing authority when stale effects are unacceptable. `LockManagerInterface` (nonexpiring locks) and `FencedLeaseManagerInterface` are deliberately not implemented. See [the Redis locking safety discussion](https://redis.io/docs/latest/develop/clients/patterns/distributed-locks/) and [expiration semantics](https://redis.io/docs/latest/commands/expire/).

## Installation and verification

The adapter requires Componenta Lock ^2.0 and Componenta Redis ^1.0; these are provisional unpublished dependencies on this integration branch. The CI path fixtures verify exact source revisions. No release is published.

```sh
composer require componenta/lock-redis
```

Run the development checks in a checkout with `composer install`, `composer test`, `composer test:pest`, and `composer analyse`.

A native runner needs no vendor directory; provide all three actual dependency source directories:

```sh
export COMPONENTA_LOCK_SRC=/path/to/lock/src
export COMPONENTA_CLOCK_SRC=/path/to/clock/src
export COMPONENTA_REDIS_SRC=/path/to/redis/src
php tests/run.php
php tests/fork.php
python3 tools/run-lua-model.py # system Lua 5.4 shared library, not Redis
php tests/transport-model.php # isolated external-driver subclass; real phpredis extension required
```

Real integration tests require phpredis 6.1+ (6.x) and a disposable local Redis instance. For example, start a dedicated container on loopback (never use a production instance):

```sh
docker run --rm -p 127.0.0.1:16379:6379 redis:7.4 redis-server --save '' --appendonly no --maxmemory-policy noeviction
# In a separate shell, after the test instance is ready:
LOCK_REDIS_TEST_PORT=16379 composer test:redis
LOCK_REDIS_TEST_PORT=16379 composer test:redis-predis
# Only on the disposable instance, with an ACL administrator as the default user:
LOCK_REDIS_TEST_PORT=16379 composer test:redis-acl
LOCK_REDIS_TEST_PORT=16379 composer test:redis-network
```

The real-server suite uses a random namespace, no `FLUSHDB`, and independent connections and worker processes. The separate ACL integration creates a random temporary restricted user and checks that denied acquisition creates no physical lease key and denied renewal preserves the absolute key expiry; it requires administrative ACL commands on the disposable server and removes only its own test user and key. See [verification](docs/verification.md) for what was actually executed and what remains unverified.

The lost-response suite additionally uses Python 3 for a disposable loopback RESP2 proxy. It forwards each selected EVAL to Redis and discards its reply only after the actual success response. The [verified CI rerun](https://github.com/componenta/lock-redis/actions/runs/47893911148) passed all four operations in all six configurations under three response faults (72 scenarios): complete reply loss, incomplete reply followed by EOF, and incomplete reply followed by read timeout. No replay was observed; resulting Redis state was checked through an independent connection. These tests do not establish safety under arbitrary network partitions or failover.

The CI AOF recovery regression uses a separate disposable instance with `appendonly yes` and `appendfsync always`, kills and restarts the same container, and checks server run identity, preserved absolute expiries, shared-owner pruning and non-resurrection of expired/released grants. This is a process-crash test with an intact AOF, not a guarantee of persistence under power loss, storage failure, truncation or promotion of a replica. No old connection or lease handle is reused across the restart.

## Mutation and load diagnostics

The shared Redis migration passed [22 Pest tests / 166 assertions, all six integration jobs](https://github.com/componenta/lock-redis/actions/runs/48967259058), [all three driver jobs](https://github.com/componenta/lock-redis/actions/runs/48967259065), [115/120 PHP mutants (95.83%) and 20/20 targeted Lua faults](https://github.com/componenta/lock-redis/actions/runs/48967259075), and [60,000 measured operations / 6,400 stress critical sections](https://github.com/componenta/lock-redis/actions/runs/48967259073). The remaining Lock adapter source achieved 105/111 executable lines (94.59%). This coverage and mutation scope excludes the extracted transport; it cannot be compared directly to the earlier combined scope. The historical results below remain revision-specific.

The [mutation audit](https://github.com/componenta/lock-redis/actions/runs/47893911128) detected 205/214 generated PHP AST mutants (95.79% strict score) and all 20 targeted Lua faults, with no unclassified errors or timeouts. All nine surviving PHP mutants remain in the denominator. The targeted Lua set is not exhaustive mutation coverage. The separate [load diagnostic](https://github.com/componenta/lock-redis/actions/runs/47877769706) measured 60,000 successful loopback lease operations and validated 6,400 mixed-mode critical sections with 16 clients. Reproduce in a disposable local environment using the development Composer root and `composer test:mutation-audit` (requires Xdebug, Redis server executable and Lua 5.4) or `LOCK_REDIS_TEST_PORT=16379 php benchmarks/latency.php` and `php benchmarks/stress.php` with the same test port. The historical full integration matrix reported 16 Pest tests, 135 assertions and 150/161 PHP lines (93.17%) before extracting the transport. See the verification record for actual configurations, latency results and limitations.

To reproduce partial response faults on a disposable loopback instance, use `LOCK_REDIS_TEST_PORT=16379 php tests/redis-network.php partial-close` and `LOCK_REDIS_TEST_PORT=16379 php tests/redis-network.php partial-timeout`. These tests forward a genuine success integer without CRLF and then either close the socket or hold it open beyond the read timeout.

The same disposable network suite accepts `request-close`, `request-timeout` and `reply-timeout` in addition to the three reply-loss modes. Request faults withhold the final argument byte and CRLF on the path to Redis, then verify the unapplied operation through an independent connection. This is not a forced short write from the phpredis syscall. See the driver-compatibility workflow for exact extension version checks.

The native driver floor is 6.1.0: unmodified phpredis 6.0.2 failed to build on PHP 8.4.28 (removed `php_rand`), and the version gate rejected the installer's fallback to 6.3.0. The [driver diagnostic run](https://github.com/componenta/lock-redis/actions/runs/47889520552) passed the full public/native suites and 24 fault scenarios each on verified phpredis 6.1.0 and 6.2.0 with PHP 8.4 / Redis 7.4.12. Older drivers are not supported by the included executor's documented deployment contract; the extension remains optional for custom transports. PHP 8.5 requires a driver build supporting PHP 8.5, as in the previous 6.3.0 matrix. The negative build result remains in the verification record.

The latest [core compatibility rerun](https://github.com/componenta/lock-redis/actions/runs/47893911148) used the reviewed Lock core at `2e88bd0` and passed all six PHP/Redis combinations, 144 network fault cases (excluding coverage repeats), and the native Linux short-write diagnostic. The [supported-driver matrix](https://github.com/componenta/lock-redis/actions/runs/47893911172) passed all three verified phpredis versions and 72 additional network fault cases. See the verification record for revision-specific results.

The unification branch delegates byte-level key validation to `Componenta\Lock\LockKey::validate()` from the next Lock core API (`^2.0`, provisional). Redis-specific namespace and TTL limits are unchanged. All CI jobs use the exact unpublished core revision `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e` via a local Composer path fixture. No development repository is committed in the production manifest and no release is published.

The Lock ^2.0 dependency is provisional and unpublished. CI installs exact Lock `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e` and Clock `728700c39c9524abb3e13b954aab1b21bdd35151` fixtures, with Clock required transitively by Lock. Standalone source-mode diagnostics require `COMPONENTA_LOCK_SRC`, `COMPONENTA_CLOCK_SRC` and `COMPONENTA_REDIS_SRC`. The Lua implementation and stored lease data format are unchanged. The shared Redis executor and keyspace replace the local transport and key construction.
