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

## Redis permission and partial-write audit

The original Lua script could create a persistent sorted set when ZADD succeeded but a subsequent ZREVRANGE or PEXPIREAT was denied. Redis 7 ACL preflight now verifies the grant/renewal write, maximum-score read and expiry command before changing the requested grant. Acquisition also checks release permission. Unexpected post-write errors attempt owner-local compensation and remain indeterminate even if compensation appears to succeed. A failed compensation can still leave a physical key without a TTL; logical expiration remains enforced under the documented assumptions.

Observed RED in the Lua command model for denied ZADD on the original script; after the patch the same model passed 100,000 random operations and 101,080 comparisons, including denied ZADD/ZREVRANGE/PEXPIREAT/ZREM, failed renewal with previous score restoration, failed shared acquisition preserving another owner, fresh-key cleanup and failed compensation followed by recovery. Observed PHP RED for the new definite-denial reply being mapped to an indeterminate exception on the old manager; both new permission-contract cases passed after the mapping change. Re-ran the five transport diagnostic groups and linted locally reconstructed/changed PHP files. Real Redis ACL behavior and the native extension remain unexecuted; the model implements a synthetic command/ACL boundary. No full post-change Pest, PHPStan or coverage result is claimed.

## Post-fix acceptance

The complete portable adapter suite was reconstructed from the published Git blobs, together with the actual required Lock core sources at the reviewed commit. Git blob hashes of the test runner, case list, fork test and LockWaiter matched the published versions. On PHP 8.4.24, `php tests/run.php`: 12/12; `php tests/fork.php`: 2/2; `php -n tests/transport-model.php`: five groups passed; `python3 tools/run-lua-model.py`: 100,000 operations, 101,080 comparisons, no mismatches. The new `tests/redis-acl.php` integration script passed `php -l`; its explicit test-port invocation stopped before connecting because the Redis extension is missing. Neither that ACL suite nor the real concurrency suite has been executed against Redis. Composer dependency resolution, Pest, PHPStan, coverage, mutation and PHP 8.5 remain unverified.

## Real-server CI matrix

The repeat local audit of `db71f61` passed all 12 native PHP contract scenarios, both fork scenarios, five transport-double groups and 100,000 Lua-model operations (101,080 comparisons). The actual local sources used match the published Git blobs. Redis, phpredis, Docker and Composer were unavailable locally; the package mirror could not be resolved. The CI workflow now requests six isolated real Redis/PHP combinations (Redis 7.0, 7.4 and 8.4 × PHP 8.4 and 8.5), validates the manifest, installs the reviewed core dependency, executes native and Pest contracts, fork checks, PHPStan, the real concurrency suite and ACL regressions. The local workflow check verified YAML structure and shell syntax only. A workflow definition or queued run is not evidence that these gates have passed; inspect the run for the specific revision before claiming real-server compatibility.


## Verified real-server matrix — 2026-12-07

The first CI run (47846598744, commit 2842201) installed the dependencies and passed the native PHP contracts, but Pest rejected static registered test closures. It did not reach the server checks. Commit a5fa080 fixes registration without weakening assertions and makes the CI gates independent after dependency installation.

The [completed rerun](https://github.com/componenta/lock-redis/actions/runs/47846923198) at commit `a5fa08094975e141b73ff0961b8e1177b5044234` returned success in all six jobs. Logs report Linux 64-bit, phpredis 6.3.0, PHP 8.4.28 and 8.5.13, Pest 4.7.8, PHPStan 2.4.0, and the reviewed Lock core at 066640622ee2e6ff654a8a63956c4af46bdd8613.

| Redis server | PHP 8.4.28 | PHP 8.5.13 |
| --- | --- | --- |
| 7.0.15 | PASS | PASS |
| 7.4.12 | PASS | PASS |
| 8.4.9 | PASS | PASS |

Each of the six jobs passed the portable 12-case contract suite, both fork checks, 12 Pest tests with 114 assertions, maximum-level PHPStan with no errors, eight real-server integration groups and two real ACL regression groups. The real-server groups exercised independent connections, shared/exclusive compatibility, stale renewal/release, independent lease expiry, binary keys, capacity reclamation, rejection of pipelines, and six concurrent clients performing 600 protected increments. Across the six isolated runs: 3,600 increments, no lost increments. ACL checks confirmed that rejected grants left no physical lease key and rejected renewals preserved the original absolute expiry. The PHP 8.4/Redis 7.0 job additionally passed the five transport-double groups and 100,000 Lua-model operations / 101,080 comparisons.

This is evidence for the tested revisions and environments, not every Redis 7.x/8.x or phpredis 6.x release. Native connection loss after a committed mutation, coverage and mutation metrics, Windows, persistence and recovery have not been independently verified by this run. Failover, Cluster, Sentinel, fencing and external stale-writer protection remain outside the supported contract. A compatible stable core release and adapter release process remain separate from this passing development matrix.

## Lost-response regression suite

The new real-server network suite uses a disposable loopback RESP2 proxy and dedicated phpredis clients. It drops a response only after receiving the actual Redis integer success reply, separately for acquire, renew, release and held. An independent connection checks committed effects; the proxy remains open for detecting replay. The suite also checks terminal indeterminate handles and rejection of further dispatch by the failed transport. It is included in each CI matrix job. Results must be taken from the run for the implementing revision, not inferred from the previous successful matrix.

### Observed real-server result — 2026-12-07

The [completed CI rerun](https://github.com/componenta/lock-redis/actions/runs/47849367488) at commit `72bf94a0039cdbe4327817f512949477264f32c7` succeeded in all six jobs. Each job passed the four lost-response regressions; the logs contain the four distinct PASS messages for acquire, renew, release and held. Total: 24/24 real-server lost-response scenarios, no command replay observed. The server versions were Redis 7.0.15, 7.4.12 and 8.4.9, with PHP 8.4/8.5 as in the previous matrix. Each job also passed 12 Pest tests with 114 assertions, maximum-level PHPStan, the portable and fork checks, 600 protected increments by six concurrent clients, and both real ACL groups. No production source changed in the lost-response test commit.

This supersedes the earlier lack of evidence for native connection loss after a confirmed operation. The scenario is deliberately a dropped complete successful reply, not a proof for every partial write, arbitrary partition, server crash, or timeout. Coverage/mutation metrics, persistence/restart recovery, Windows and other phpredis versions remain unverified. No stable release or expanded failover/fencing contract is claimed.

## AOF recovery regression

A new regression seeds real shared/exclusive leases, shortened and extended TTLs, a released grant and a short exclusive grant on an isolated Redis configured with `appendonly yes` and `appendfsync always`. CI kills the process, waits for short leases to expire, restarts the same container with its data intact, and verifies a changed server run ID, original absolute deadlines, shared/exclusive exclusion, renewal/release of a new reader and non-resurrection. Tests use fresh connections after restart and remove only their random fixture keys. The implementing CI run must complete before recording a result. This checks process crash with an intact AOF, not power-loss durability or unsafe failover.

## PHP line coverage measurement

The selected PHP 8.4/Redis 7.4 CI job enables Xdebug and starts line coverage in a temporary CLI ini file inherited by independently launched PHP workers. The native contract, fork, real Redis, ACL and lost-response suites are executed under instrumentation. Actual Xdebug line maps are merged by source path and line, including unused executable lines and excluding dead lines. Missing concrete source files and empty denominators fail the measurement. The executor interface contains no executable behavior. This is PHP line coverage, not branch/path, Lua or mutation coverage. The observed denominator and result must be taken from CI; no score is claimed in advance.

The first measurement run completed all instrumented tests but rejected the coverage-prepend file, compiled before the Xdebug filter was installed. A tooling-only fix filters whole files outside `src/` at collection time and preserves every source line status. The next measurement (run 47862900936) reported 132/150 executable PHP lines (88.00%), with 13 process reports. The following contract additions cover reentrant operations, unexpected read failures, invalid serialized ownership and actual native driver configuration/reply failures; they use public boundaries and do not change production code or weaken the coverage denominator. Final counts depend on the CI run of these additions.


### Observed AOF recovery and PHP coverage — 2026-12-07

The [AOF recovery matrix](https://github.com/componenta/lock-redis/actions/runs/47862251735), commit d672c72, completed successfully in all six jobs. The three PHP 8.4 jobs on Redis 7.0.15, 7.4.12 and 8.4.9 additionally passed the process-kill/restart scenario: confirmed live grants preserved their absolute expiries and expired or released grants did not resurrect. This is a same-instance recovery test with intact AOF and appendfsync always, not a proof of power-loss durability or failover safety.

The coverage measurement initially failed on the instrumentation file itself, not on production behavior; commit 0d49966 restricts collection to the production source directory. The first valid measurement (run 47862900936) was 132/150 executable PHP lines (88.00%). Additional public ownership and real native phpredis boundary tests (5b23730) increased coverage without modifying production code or changing the denominator.

The [final CI run](https://github.com/componenta/lock-redis/actions/runs/47863259983) at commit `5b237306e32691a1b5cd4fbab682cc77f7a23239` completed successfully in all six configurations. The PHP 8.4/Redis 7.4 coverage job recorded 15 Pest tests and 129 assertions, PHPStan maximum-level success, and 141/150 executable PHP lines (94.00%) merged from 14 process reports:

| Source file | Executed / executable lines | Uncovered lines |
| --- | ---: | --- |
| Internal/RedisLease.php | 36/36 | — |
| RedisLeaseManager.php | 65/71 | 33, 40, 45, 60, 61, 112 |
| RedisScriptExecutorInterface.php | 1/1 | — |
| Transport/PhpRedisExecutor.php | 39/42 | 30, 85, 86 |

This measurement includes the portable, fork, real Redis, ACL, network fault and native transport test suites. It does not measure Lua, branch coverage or mutation score. The nine remaining lines cover exceptional platform, file, randomness, process-change and native driver-validation failure paths. A dedicated high-load benchmark, partial socket-write and prolonged partition tests, Windows and mutation testing remain outside this verification run. No stable release or broader distributed failure guarantees are claimed.

## Mutation diagnostics

The new mutation workflow uses Infection's default PHP AST profile (including uncovered lines), then physically copies the source and the actual existing contract/diagnostic suites into an isolated fixture for each mutation. Surviving mutations reach a freshly started loopback Redis server. A separate set of named Lua faults exercises exclusion, expiry, capacity, stale ownership, permission preflight and compensation. Only detected contract violations count as kills; invalid source, execution errors and timeouts remain in the denominator. The targeted Lua score is not exhaustive Lua mutation coverage. The workflow retains every generated record and the results for review. No score or passing run is claimed until execution completes.

The first mutation run (47868199890) generated 193 PHP AST mutants and 20 targeted Lua faults. Strict initial counts were PHP 143 killed / 18 survived / 32 unclassified execution errors; Lua 16 killed / 4 unclassified errors. The transport model originally allowed unexpected exceptions to escape without a named failed contract; the Lua model also lacked an infinite-score upper bound. These are test harness gaps, not evidence that an unclassified error was a kill. The follow-up tests explicitly assert accepted 1 ms TTL, zero TTL on inspection/release, inherited terminal handle behavior, precise fork outcomes, transport reentry, post-validation disconnection, false timeouts and preserved error causes. Unexpected exceptions inside the controlled transport or Lua behavior scenarios now fail their named contract; startup/fixture failures remain separate. No generated PHP mutant or targeted Lua fault is removed from the denominator.


### Verified mutation results — 2026-12-07

The [completed mutation audit](https://github.com/componenta/lock-redis/actions/runs/47869442311) at commit `1b1912cf0a106288b6b02de15fa0438131cdf8a5` used Infection 0.35.15 and a disposable Redis 8.0.5 executable, physically mutated source copies, the real core dependency, and the portable, fork, transport-model, Lua-model and real Redis suites. The unmodified isolated baseline passed before mutation execution.

| Mutation set | Total | Detected | Survived | Errors/timeouts/invalid | Strict score |
| --- | ---: | ---: | ---: | ---: | ---: |
| Generated PHP default AST profile | 193 | 187 | 6 | 0 | 96.89% |
| Named Lua behavioral faults | 20 | 20 | 0 | 0 | 100% of selected faults |

The PHP denominator includes every generated mutant. The six remaining mutants are removal of the repeated process assertion in `RedisLeaseManager::transition` (line 93), removal of throws for unsupported integer width (33), PID acquisition failure (40), missing script (45), randomness failure (61), and executor PID acquisition failure (transport line 30). The second manager process check is defense in depth; the exceptional paths remain incompletely exercised and are not assumed equivalent or excluded. The Lua score covers only the named fault set. The CI artifact retains the generated mutations and individual results.

The [latest complete compatibility run](https://github.com/componenta/lock-redis/actions/runs/47869442301) for the same revision passed all six PHP/Redis configurations. The PHP 8.4 / Redis 7.4 coverage job recorded 16 Pest tests / 135 assertions, six fork groups, maximum-level PHPStan with no errors and 142/150 PHP executable lines (94.67%) from 18 process reports. Uncovered lines: manager 33, 40, 45, 60, 61; transport 30, 85, 86. This is PHP line coverage, not branch or Lua coverage. Source blob hashes for all four PHP source files and the Lua script match the previous reviewed production revision.

### Observed load diagnostic

[Load run](https://github.com/componenta/lock-redis/actions/runs/47868648502), commit 58b9940: PHP 8.4.28, Redis 8.4.9, loopback Docker, no persistence, sequential client, 5,000 four-operation cycles per scenario. Each sample measures the public operation end to end; every operation must succeed. Shared preloads remain held and are checked after each scenario.

| Scenario | Operations | Ops/s | Acquire p50/p95/p99 (us) |
| --- | ---: | ---: | --- |
| Exclusive | 20,000 | 9,445 | 113.44 / 145.76 / 169.32 |
| Shared with 32 owners | 20,000 | 9,310 | 115.27 / 143.53 / 208.78 |
| Shared with 1,023 owners | 20,000 | 9,680 | 113.73 / 131.97 / 145.94 |

A separate contention test used 16 independent PHP processes and 6,400 mixed critical sections (1,600 exclusive writes, 4,800 shared reads). The independently synchronized observer records entrants without holding its observation lock during protected work. It observed a maximum of eight simultaneous readers, zero incompatible overlaps, unchanged shared reads, and the exact final counter. Elapsed 5.302 s, approximately 1,207 critical sections/s including the observer and protected work. One CI measurement is not a performance regression baseline or production capacity guarantee. Remote networks, persistence-enabled throughput, arbitrary network partitions, Windows and expanded failover/fencing remain outside these checks. No production code change or stable tag was required by this audit.

## Incomplete integer reply regression

Source review of phpredis 6.0.0, 6.1.0 and 6.3.0 found that the native RESP integer parser consumes a line using PHP streams and parses the numeric prefix without verifying CRLF. A local PHP 8.4 socket-pair check confirmed that a partial line can be returned on EOF and on timeout. The real Redis RED run 47877133205 at commit d0b4bcf confirmed that the original adapter returned successful acquisition after a proxy delivered only `:1` from an actual server reply and closed the connection. The previously passing complete-response-drop test did not cover this defect.

The native executor now establishes a receive-byte baseline before dispatch and compares the consumed delta with the canonical integer frame length (sign/digits plus colon and CRLF). phpredis 6.x exposes these counters and counts both the reply type byte and the consumed line. A truncated frame or invalid post-dispatch counter produces an indeterminate mutation or failed inspection and permanently rejects subsequent dispatches. A failed baseline is a definite pre-dispatch error. The check relies on the existing dedicated, trusted connection assumption; it is not a general RESP parser or protection against a malicious server. The Lua and custom executor contracts are unchanged. The new CI run must verify the fix and report its updated coverage and mutation results.

The first fixed integration run (47877462315) passed the partial-close and partial-timeout regression groups on all six configurations, but PHPStan 2.4's Redis stub inferred a nested array for `getTransferredBytes()[1]`. The native phpredis source constructs a flat pair of longs. The boundary validator now accepts an array with unknown element types and validates the received counter explicitly, retaining strict PHPStan settings and the runtime framing check.


### Verified incomplete-reply fix

[Final integration run](https://github.com/componenta/lock-redis/actions/runs/47877769951) at commit `c197343f4ba4fd6dbe7ab7d447a4f61fb58c4939`: six of six PHP/Redis configurations passed, including maximum-level PHPStan, 16 Pest tests / 135 assertions, six fork groups, ACL checks, the AOF restart regression in three server configurations and mixed concurrent writes. The four lease operations were each tested with complete reply loss, partial reply followed by EOF, and partial reply followed by read timeout in every configuration: 72/72 scenarios, including 48 new incomplete-response cases. The native runtime is phpredis 6.3.0; older phpredis versions were reviewed at source level, not executed in this matrix.

The coverage job recorded 150/161 executable PHP lines (93.17%) from 20 process reports. The earlier 142/150 measurement belongs to the pre-fix source revision. The additional validation and pre-dispatch failure paths increase the denominator; no lines were removed to improve the percentage.

[Final mutation audit](https://github.com/componenta/lock-redis/actions/runs/47877770052): 205/214 generated PHP mutants detected (95.79%), nine survived, no unclassified errors or timeouts. All 20 named Lua mutants were detected. The mutation denominator increased after the production change; every generated mutant remains included. This is not exhaustive Lua mutation coverage.

[Post-fix load run](https://github.com/componenta/lock-redis/actions/runs/47877769706): 60,000 successful loopback operations (6,247 / 6,225 / 6,053 ops/s for exclusive / shared-32 / shared-1023), and 6,400 mixed-mode critical sections with 16 clients, 1,600 writes, 4,800 reads, no incompatible overlap or lost updates. Absolute timings vary between CI machines; these independent measurements do not quantify the incremental cost of the new validation. A paired benchmark under identical conditions would be needed for that conclusion.

Remaining limits include partial outbound requests, arbitrary network partitions, Windows, persistence-enabled throughput, native execution on older phpredis versions, and the existing unsupported distributed failure models. The new framing check is for canonical integer replies on an exclusively used connection to a trusted server, not a general validation layer for hostile RESP messages.

## Request truncation and driver compatibility diagnostics

The loopback proxy now also forwards an incomplete EVAL request (the last argument byte and CRLF are withheld), then closes the connection or leaves it open past the read timeout. An independent Redis connection checks that the grant was not created, renewal did not change the absolute expiry, and release did not remove the owner. The client must still conservatively report an indeterminate mutation or failed inspection and must not replay. A silent timeout after a fully executed command is a separate fault. These tests exercise incomplete delivery at the server, not a forced short return from the native client's socket-write syscall. The regular matrix exercises all six fault modes. A separate driver matrix requests phpredis 6.0.2, 6.1.0, 6.2.0 and 6.3.0 on PHP 8.4 / Redis 7.4, verifies the actual installed version, and runs existing public and native integration tests. Results are not inferred from requested configuration.

### Verified driver floor and request diagnostics

At commit `24f8f0964eec9102efeec2796a5f31cf4117ee6c`, the [compatibility run](https://github.com/componenta/lock-redis/actions/runs/47889520552) completed the jobs for phpredis 6.1.0 and 6.2.0 on PHP 8.4 / Redis 7.4.12. Each job verified its actual extension version, passed the 16 portable contracts, fork checks, real-server integration, ACL and native transport tests, and all 24 network fault scenarios (six modes × four operations). The 6.0.2 job failed during extension setup: `library.c:2885` refers to `php_rand`, removed in the supported PHP runtime. The version gate detected the fallback to 6.3.0; no compatibility pass is claimed for 6.0.2. Upstream phpredis 6.1.0's package changelog and source include PHP 8.4 compilation fixes. The documented native driver floor and development dependency are therefore raised to 6.1; the required minor-version matrix retains 6.1.0, 6.2.0 and 6.3.0. This is a dependency compatibility correction, not a change to the lease protocol, implementation or optional custom transport contract.

The PHP 8.4 / Redis 7.0.15 job of the [expanded integration run](https://github.com/componenta/lock-redis/actions/runs/47889520653) also passed all 24 network fault scenarios, Pest (16 tests, 135 assertions), PHPStan MAX, the Lua model (100,000 operations / 101,080 comparisons), and AOF restart. The other jobs were queued or running at this checkpoint; the previous fully successful matrix is linked above. These diagnostics distinguish a request truncated before Redis could execute it from a completed command whose response never arrived. They do not force a native socket-write short return or prove correctness for all network partitions. Production files are unchanged from the previously verified incomplete-reply fix.

### Completed compatibility matrices

All supported minor-version jobs in the [historical driver run](https://github.com/componenta/lock-redis/actions/runs/47889520552) passed; only the 6.0.2 installation failed as described above. After correcting the native driver floor, all six jobs of the [expanded integration matrix](https://github.com/componenta/lock-redis/actions/runs/47890223531) and all three supported [driver jobs](https://github.com/componenta/lock-redis/actions/runs/47890223916) completed successfully at ac1d5f9. The six integration jobs executed 24 network fault scenarios each (144 passes, excluding coverage reruns); the three separate exact driver jobs executed 24 each (72 additional passes). Pest 16 tests / 135 assertions, PHPStan MAX, AOF recovery and the Lua model passed. Coverage remained 150/161 PHP executable lines (93.17%). The [mutation run](https://github.com/componenta/lock-redis/actions/runs/47890223458) detected 205/214 PHP AST mutants (95.79%) and 20/20 named Lua mutants without unclassified errors/timeouts. All production files remained unchanged.

## Native partial socket-write diagnostic

The existing request-truncation proxy models incomplete delivery but cannot force the native writer to receive a short send return. The new Linux-only test fixture interposes libc send solely in isolated CLI test processes and only for the chosen random namespace on an explicit IPv4 loopback test endpoint. It delivers all but three bytes of the actual EVAL frame, returns that positive short count and then injects EPIPE on the remaining write. It records counts, not payloads. A missing fault, replay, or unexpected event fails the test. Each of the four operations uses a fresh process, and an independent connection checks that the original server state was unchanged. Mutation classification, handle terminal state and rejection of subsequent dispatch are asserted at the existing public boundaries. No production transport code is changed.

The local smoke test built the interposer with GCC warnings-as-errors and used PHP 8.4.24's real TCP stream writer: send reported 80 of 83 bytes, the subsequent three-byte send received EPIPE, PHP fwrite returned 80, and the receiving socket observed precisely the 80-byte prefix. The PHP integration worker passed lint. This smoke test is not phpredis or real Redis evidence. The selected CI job on PHP 8.4 / Redis 7.4 must confirm the complete native driver path. This is a deterministic fault-injection test of a short write followed by EPIPE, not a proof of all kernel, TLS, or Windows socket failure modes.


### Observed native short-write result

The [completed CI run](https://github.com/componenta/lock-redis/actions/runs/47891774868) at commit `7ee9b6df1f95e4370c8c88dec28e1b81d5642eb2` passed all six configurations. The selected Linux job used PHP 8.4.28, phpredis 6.3.0 and Redis 7.4.12. All four fresh native test processes recorded a positive short send followed by an injected EPIPE, and independently confirmed the server state was unchanged:

| Operation | Requested bytes | Delivered bytes | Result |
| --- | ---: | ---: | --- |
| acquire | 4432 | 4429 | PASS |
| renew | 4431 | 4428 | PASS |
| release | 4428 | 4425 | PASS |
| held | 4425 | 4422 | PASS |

No replay or later dispatch by the failed transport was observed. Mutating operations reported an indeterminate outcome; held reported a failed inspection. The full compatibility matrix, PHPStan MAX, Pest (16 tests, 135 assertions), AOF regression and coverage (150/161 executable PHP lines, 93.17%) remained successful. The production files are unchanged from the previously mutation-tested revision. The test deliberately interposes the send return in isolated Linux CLI processes; it does not claim exhaustive testing of native kernel failures, TLS writes, Windows or arbitrary network partitions.

## Cross-package control rerun

Development dependency commit `c9546489301b15015db0221c12418fde5a010ee3` pins Lock core at `2e88bd0c13e9650e6cb984ab9e62a86254beb469`, whose default native clock wrappers preserve the raw value for runtime validation and whose Pest/PHPStan checks pass. The [full integration run](https://github.com/componenta/lock-redis/actions/runs/47893911148) completed 6/6 and verified the installed core commit. The [driver run](https://github.com/componenta/lock-redis/actions/runs/47893911172) completed 3/3 (6.1.0, 6.2.0, 6.3.0). Both matrices execute 24 network cases per job (216 passes excluding coverage reruns); native short write 4/4, Pest 16/16 with 135 assertions, PHPStan MAX and AOF checks remained successful. The coverage job reported 150/161 executable PHP lines (93.17%). The [mutation run](https://github.com/componenta/lock-redis/actions/runs/47893911128) reported 205/214 detected PHP mutants (95.79%) and 20/20 targeted Lua faults, with no unclassified errors or timeouts. No production source of the Redis adapter changed. Prior limits remain in force.

## Unified Lock / Clock integration

The exact unpublished Lock `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e` and Clock `b0ca06ebc4af660e70e533ab1a8528a4d7e50cb9` trees are installed in each driver, Redis-version, load and mutation job. Provisional Lock 2.0 and Clock 2.1 package metadata exists only in disposable CI checkouts. The existing bounded-wait composition test uses actual shared ManualMonotonicClock and ManualSleeper instead of obsolete timing closures. It retains the two-millisecond timeline, original indeterminate exception identity, three calls, and unchanged TTL. Isolated physical mutants and the php -n transport model receive both dependency source paths; no duplicate source or fake clock implementation is introduced. No Redis production source or Lua behavior changes. No release authorized.

## Shared Clock fixture alignment

The candidate Redis-version, driver-compatibility, load and mutation matrices pin Clock `728700c39c9524abb3e13b954aab1b21bdd35151` instead of `b0ca06ebc4af660e70e533ab1a8528a4d7e50cb9` to exercise shared raw-reading validation and the integer fast path. The exact-source guards include MonotonicReading and MonotonicClock. The Lock core revision, native Redis implementation, Lua behavior, test cases and mutation settings are unchanged. Historical verification results remain attached to their original revisions. Acceptance requires a successful new CI run; no release is authorized.

## Shared Redis transport integration — 2026-12-12

Candidate branch: refactor/unify-redis-transport, based on unified Lock/Clock revision 1bb40a0. The dependency componenta/redis ^1.0 is provisional; all CI jobs install and compare the exact source at 144fb985fa9409315061ca03ce3fbfbad48415b9 using a disposable Composer path fixture. Existing Lock and Clock fixture revisions are unchanged. No production path repositories, compatibility aliases or duplicate transport implementations remain in the candidate.

RedisLeaseManager consumes the shared RedisScriptExecutorInterface and RedisScript with reserved-error recovery disabled. RedisKeyspace preserves the exact physical key format. The existing Lua file and lease handle implementation are byte-identical to the parent revision. Integer reply validation and all lease/ACL/deployment semantics remain in Lock. Confirmed non-execution maps to LockException; possible mutation failures map to IndeterminateLockException, while failed inspection maps to LockException. The original neutral transport exception is preserved as the previous cause. A read-failure exception unexpectedly raised by a mutating transport is treated conservatively as indeterminate.

| Gate | Observed evidence |
| --- | --- |
| TDD RED | [08aff7a / CI](https://github.com/componenta/lock-redis/actions/runs/48967033012): 16 existing Pest cases passed; all 6 new migration cases failed at the old interface type boundary. |
| TDD GREEN and full integration | [a3cb143 / CI](https://github.com/componenta/lock-redis/actions/runs/48967259058): 6/6 jobs, 22 Pest cases / 166 assertions, PHPStan MAX, fork isolation, ACL, 144 network fault cases, 4 Linux native short-write checks, AOF recovery. |
| Driver matrix | [CI](https://github.com/componenta/lock-redis/actions/runs/48967259065): 3/3 exact phpredis releases 6.1.0, 6.2.0 and 6.3.0; 72 additional network fault cases. |
| Lua model and external-driver model | 100,000 Lua model operations / 101,080 comparisons, 10 transport-model scenarios. The latter uses a subclass double of the real installed extension; it is not evidence about real Redis. Real-server regressions are separately run. |
| Adapter executable PHP lines | 105/111 (94.59%), RedisLease 36/36, manager 69/75; scope excludes shared transport and Lua. |
| Mutation | [CI](https://github.com/componenta/lock-redis/actions/runs/48967259075): 115/120 generated PHP mutants detected (95.83%), 5 survived; 20/20 named Lua mutants detected. No timeouts or unclassified errors. |
| Load | [CI](https://github.com/componenta/lock-redis/actions/runs/48967259073): 60,000 measured operations, 12,657–12,924 ops/s across three profiles, 16 clients and 6,400 critical sections (no incompatible overlap or lost updates). No controlled before/after performance comparison. |

The migration does not remove existing domain regression checks. Transport-specific diagnostics were adapted to the common contract, including the native external-driver subclass model, and remain in this consumer as regression evidence for the pinned dependency. The mutation and coverage scope now excludes the extracted transport; its own mutation audit remains a gate in componenta/redis. No independent sub-agent review was performed. No stable dependency release, merge to main or migration of other consumers has been performed. Existing primary-only limitations remain in force.

## Paired shared Redis migration benchmark — 2026-12-12

[Load CI 48976610232](https://github.com/componenta/lock-redis/actions/runs/48976610232), revision 332eb6e, compares exact pre-migration adapter 1bb40a0d4fc7241651c9971b9b5057132767fdb1 with the migrated source, using the same installed Lock, Clock and Redis dependencies. PHP 8.4.28, phpredis 6.3.0, Redis 8.4.10. The Lua files are byte-identical (CI cmp). Each trial uses a unique namespace, 50 warmup cycles and 300 measured acquire/held/renew/release cycles, repeated in five alternating-order pairs. All confirmed lease operations, retained shared owners and removal of the final Redis key are checked. The comparison includes 9,000 measured cycles / 36,000 operations; setup, warmup and cleanup are outside the measured intervals. The initial benchmark run [48976382900](https://github.com/componenta/lock-redis/actions/runs/48976382900) failed on a fixture key containing an ASCII control byte, outside LockKey's existing contract; the corrected benchmark preserves a valid non-UTF8 key without weakening production validation.

| Existing shared owners | Baseline cycle p50/p95/p99 (us) | Migrated cycle p50/p95/p99 (us) | Median paired mean latency ratio |
| ---: | --- | --- | ---: |
| 0 (exclusive) | 400.474 / 468.526 / 494.545 | 433.223 / 486.222 / 524.530 | 1.0749 |
| 32 | 392.111 / 459.703 / 485.571 | 418.680 / 482.416 / 508.927 | 1.0781 |
| 1023 | 430.819 / 483.719 / 503.638 | 424.269 / 483.829 / 509.798 | 1.0285 |

Percentiles are medians of five individual trial percentiles, not pooled percentiles. The paired mean cycle ratios show 7.49%, 7.81% and 2.85% higher latency in this CI experiment. Ratios varied between trials. Full JSON artifact 16617597792 contains per-operation results and pair ratios. The existing independent latency suite completed 60,000 operations; contention oracle completed 6,400 critical sections across 16 clients without incompatible overlap or lost updates. The functional CI [48976610271](https://github.com/componenta/lock-redis/actions/runs/48976610271) passed. This is a serial loopback comparison, not a production throughput or latency guarantee. No production code, persisted format, dependency versions or main branch changed. Further optimization must preserve the shared execution contract and non-replay guarantees.

## Shared keyspace optimization integration — 2026-12-12

All four CI workflows now pin `componenta/redis` at `5b6419b56e24c0f20a1b9b9a358cb052ba431882` on its unification branch. That change precomputes the immutable key prefix, while preserving public key bytes, validation and serialization. Lock source, Lua and production Composer constraints are unchanged.

Local candidate acceptance at consumer `e8e3840`: PHP 8.5.13, phpredis 6.3.0 and disposable Redis 7.4.2; 22 Pest tests / 166 assertions, 16 portable cases, process isolation, real concurrent lease operations, ACL/configuration and all 24 transport regressions passed, with PHPStan MAX and platform requirements. Installed Redis source was compared by SHA-256, including RedisKeyspace `3583f87d162d9fcda627659bd6f2802a9e0b486bd117c31abc89cba5568f7c07`. Full native-driver and server matrices continue in existing CI.

An isolated performance comparison kept this consumer/transport fixed and changed only the loaded keyspace class. Five alternating pairs completed 3,000 measured acquire/held/renew/release cycles (12,000 operations); lease and cleanup checks passed. Median paired mean cycle ratio was 0.9351, with range 0.4736–1.2744. The environment is too noisy to establish a complete operation speedup; the central package's key-assembly microbenchmark is a separate measurement. No main merge or release.

## Preserve shared Redis local-refusal semantics — 2026-12-12

The shared `RedisScriptExecutorInterface` explicitly guarantees that its
`InvalidArgumentException` occurs before dispatch. The migration caught this
exception as an arbitrary `Throwable`, incorrectly reporting an indeterminate
mutation. After a refused renewal or release, that classification permanently
invalidated the otherwise usable lease handle.

`RedisLeaseManager` now handles this declared pre-dispatch failure together
with `RedisNotExecutedException`: it raises an ordinary `LockException` and
preserves the original cause. Local namespace/key/TTL validation remains at
its existing boundary. Unexpected failures after possible execution retain
the conservative indeterminate classification. The change adds no replay.

| Local evidence on PHP 8.5.13 | Result |
| --- | --- |
| Prior migration-test baseline | 6 passed / 27 assertions |
| New public regressions before production change | 3 failed, 7 passed / 38 assertions; acquisition, renewal and release returned the wrong exact exception class |
| The same assertions after the one-line catch correction | 10 passed / 53 assertions |
| Final Pest suite | 26 passed / 199 assertions |
| Portable contracts and PHPStan MAX | 16 cases, zero failures; no analysis errors |
| Disposable Redis 7.4.2 / phpredis 6.3.0 | Real lease operations, process isolation, ACL/configuration, existing 24 transport regressions and platform checks passed |

The tests use the approved external script-execution boundary with real
manager/lease objects. They verify the original cause, no automatic extra
attempt, retained ownership capability after a definite refusal, successful
explicit recovery and terminal release behavior. A read-only refusal is a
passing control on both old and new implementations.

The existing portable non-execution case was also extended to this declared
exception type, so the same public guarantee enters the separate custom
mutation harness. That extension followed the observed RED/GREEN sequence;
it is not represented as an additional historical RED. Remote coverage,
mutation, native-driver and server matrices remain separate evidence.
Only `refactor/unify-lock-contracts` is changed; Lua, stored key bytes and
the exact shared Redis source pin `5b6419b` are unchanged. Published correction
`adf71482d3b10571eab08b0ac83389615f46702e` passed
[six compatibility jobs](https://github.com/componenta/lock-redis/actions/runs/48986212274),
[three native-driver jobs](https://github.com/componenta/lock-redis/actions/runs/48986212298),
[mutation](https://github.com/componenta/lock-redis/actions/runs/48986212250) and
[load](https://github.com/componenta/lock-redis/actions/runs/48986212241).
Its adapter mutation result is 117/122 PHP mutants detected (95.90%) and
20/20 named Lua faults; executable PHP line coverage is 105/111 (94.59%).

## Predis and native lease interoperability — 2026-12-12

The shared script contract already permits a Predis binding, but the consumer's
real-server checks exercised only its native binding. The new explicit
`composer test:redis-predis` profile composes real RedisLeaseManager,
RedisScriptExecutor and PredisExecutor/PhpRedisExecutor instances on independent
connections to the same disposable primary and random namespace. Production
PHP, Lua, stored keys and the shared Redis source pin are unchanged.

Ten public scenarios exercise both transport directions: exclusive ownership
and renewal, shared-reader exclusion of writers, distinct textual/binary keys,
and stale renewal or release after the other transport acquires a successor.
The expired handle is not inspected before the stale mutation, so the final
case reaches the real server rather than relying on a previously marked local
loss. Assertions use lease methods and acquisition results; they do not depend
on private tokens, Redis fields or client-library internals.

The fixture tracks every granted handle, releases it before closing connections,
and uses bounded TTLs. No global key flush is used. It lives in `integration/`
and is selected explicitly, preserving the existing offline default Pest suite.
Predis is a development-only dependency. The existing six PHP 8.4/8.5 and
Redis 7.0/7.4/8.4 CI combinations run the new profile after Redis is ready.

| Local acceptance | Observed result |
| --- | --- |
| Mixed Predis/native profile | 10 tests / 64 assertions, no skips |
| Existing default Pest suite | 26 tests / 199 assertions |
| Portable contracts | 16 cases, zero failures |
| PHPStan MAX and strict Composer validation | Passed |
| Dependency identity | All 20 shared Redis source files match the reviewed pin; all 679 installed Predis source files match the existing Queue 3.8.0 fixture |

Runtime: PHP 8.5.13, Redis 7.4.2, phpredis 6.3.0 and Predis 3.8.0. Local
installation added only Predis 3.8.0 and its PSR HTTP Message 2.0 dependency;
existing installed dependency versions did not change. Independent review
found no blocker in fixture ownership, cleanup, dataset directions or CI
placement. This closes an integration evidence gap; it is not a production
bug fix or a historical RED/GREEN claim. The consumer's existing native fault,
driver, load and custom mutation profiles retain their separate scopes.

## Shared lease script construction — 2026-12-13

The baseline is `b771c570772e3c8e1cef310fff79c0e7bc2cef11`. Each manager
previously read the same 4,224-byte packaged Lua file and allocated its own
RedisScript. RedisScript is a final readonly value containing only the source
string and the reserved-error flag; it contains no connection, namespace,
PID, ownership token, callback or mutable nested object.

RedisLeaseManager now retains one lazily loaded script in a constructor-local
static. A private typed loadScript() method preserves the existing source-read
validation and LockException. PHP-width, namespace and PID checks still run
before consulting the cache. Executor, keyspace, PID and busy state remain
per manager. The script's reservesTransportErrors flag remains false; the
Rate Limiter's stronger reservation promise was not copied into Lock.
Lua bytes, stored keys, public signatures, lease transitions, dependencies,
tests, workflow and thresholds are unchanged.

After the first successful load, managers in the same PHP execution reuse
those bytes. Updating the package requires restarting long-running workers;
creating another manager does not reload the file. Ordinary PHP request state
is not a shared cross-request cache. One script remains after the managers
are released. A failed initial load leaves the cache uninitialized so a later
construction can retry; this failure-path conclusion comes from source review,
not a newly executed missing-file diagnostic. The English and Russian usage
guides state the worker restart requirement.

### Existing contract acceptance

The existing baseline and final candidate used PHP 8.5.13, Pest 4.7.8,
PHPUnit 12.5.33, PHPStan 2.4.0 and Composer 2.11.2. The initially missing local
vendor environment was reconstructed from existing tools without installing
or updating package versions. The actual dependency sources were compared
against all Git blobs: Lock core `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e`
(18 files), Clock `728700c39c9524abb3e13b954aab1b21bdd35151` (29 files), and
Redis `5b6419b56e24c0f20a1b9b9a358cb052ba431882` (20 files). Explicit source
bindings prevented the tools' own Composer environment from choosing another
Componenta revision.

| Existing check | Baseline | Final candidate |
| --- | --- | --- |
| Pest | 26 passed / 199 assertions, no skips | 26 passed / 199 assertions, no skips |
| Portable contracts | 16 cases / zero failures | 16 cases / zero failures |
| Fork isolation | Six PASS groups | Six PASS groups |
| PHPStan MAX | No errors | No errors |
| Composer validate --strict | Passed | Passed |

Portable cases also run through Pest and are not added as unique tests.
All 31 selected source/test/resource/manifest/workflow hashes were stable
during each accepted gate. Only RedisLeaseManager differs from baseline in
that set. The exact final manager SHA256 is
`7781980a6e65a7711b0aa2bf46a683b69b919270872137a4068674a3d3cd49d2`.
The local PHP currently lacks ext-redis, so the existing mixed Predis/native
profile was not run or counted locally; the published candidate requires its
ordinary PHP/server and supported-driver CI matrices.

An initial cache prototype passed the behavior suites but failed PHPStan's
assign.propertyType rule because its local static was inferred as mixed at
the property assignment. The final typed loader and null-coalescing assignment
resolve that finding without suppressions or added runtime type guards. The
five existing commands were repeated after that concrete correction and
passed. This is a behavior-preserving optimization with a passing baseline,
not a production bug-fix RED/GREEN claim. No new behavior test or seam was
introduced.

### Constructor and retained-allocation measurement

The [portable benchmark](../benchmarks/README.md) runs baseline and candidate
source snapshots in separate fresh PHP processes, with the same exact
dependency environment. It rejects preloaded adapter symbols and prevents
Composer fallback after an absent or incomplete selected-source mapping.
Only the external executor is replaced; it throws if construction attempts
an operation. Manager, keyspace and script implementations remain real.

The first harness attempt stopped before construction because the dependency
bootstrap reused the worker's prefix variable. Requiring that bootstrap inside
a static closure fixes the scope collision. That setup failure produced no
accepted performance sample. After the subsequent production typing correction,
the exact final source was remeasured rather than reusing prototype numbers.

The accepted comparison uses nine alternating pairs, 5,000 measured
constructions per profile per revision, and 100 unmeasured constructions after
the first manager. Both revision order and profile order alternate. PHP 8.5.13
CLI is 64-bit, with OPcache CLI, JIT, PCOV and Xdebug modes disabled. Namespace
strings are prepared outside timing; validation and per-manager keyspace
creation remain inside it. Batch means include reassignment/destruction of
the preceding manager; destruction of the final one is outside the timer.

| Final candidate constructor timing | Baseline | Candidate |
| --- | --- | --- |
| Default namespace, repeated construction | 2,188.361 ns | 278.8722 ns |
| Sixteen prepared namespaces, repeated construction | 2,233.6566 ns | 299.8032 ns |
| First manager, default namespace | 57,115 ns | 47,691 ns |
| First manager, prepared namespace | 49,504 ns | 43,525 ns |

First-manager values are medians of first observations, not batch means. Class
definitions and inputs were loaded first, and source hashing had read the Lua
file; the operating-system file cache was not flushed. These observations do
not establish cold disk/startup or application request improvement. The
accepted gain concerns repeated manager construction, not EVAL, acquire,
inspection, renewal, release or network throughput. Existing callers usually
construct one manager and reuse it, so they may see no practical benefit.

| Retained managers, allocation delta after definitions including warmup and retaining array | Baseline default | Candidate default | Baseline prepared | Candidate prepared |
| --- | --- | --- | --- | --- |
| 1 | 9,352 B | 9,760 B | 9,368 B | 9,776 B |
| 64 | 554,792 B | 34,064 B | 555,816 B | 35,088 B |
| 256 | 2,220,584 B | 111,632 B | 2,224,680 B | 115,728 B |
| 512 | 4,444,712 B | 218,128 B | 4,452,904 B | 226,320 B |

These deltas start after definitions, executor, namespace strings and
provenance metadata are loaded; that setup is excluded. The default one-manager
sample starts at 1,851,376 PHP allocation bytes for baseline and 1,853,136 for
candidate, a separate 1,760-byte difference whose setup components were not
isolated. The single-manager retained delta then increases by 408 bytes;
this is not the complete process or package overhead. After releasing up to 256
managers, measured residual allocations are 496 bytes before and 9,176 bytes
after the change, a fixed difference of 8,680 bytes. At 512 both variants have
an additional 8,192-byte residual; its origin was not isolated. These are
memory_get_usage(false) observations, not RSS or proof of leak freedom.

The [compact result record](evidence/constructor-comparison-2026-12-13.json)
preserves every raw timing and memory result, execution order, source/resource
hash, benchmark hash, fixture pin and runtime setting without repeating the
same definition metadata for each subprocess. The full process report SHA256
is `5e91d0e5017353a7f2a48153bb82122f9866f8d6c7965419b8a4431716088f9d`.
Measured and accepted production bytes match; no source/resource changed
during the comparison. No time-based assertion or new performance threshold
was added.

PHP Pro, Pest Testing, the verified original TDD snapshot and Design Software
Interfaces guided the contract and verification. Ordinary independent reviews
covered the cache ownership/lifetime and benchmark method; these are not an
external certification. The prior exact baseline's
[PHP/server matrix](https://github.com/componenta/lock-redis/actions/runs/48994464431),
[driver matrix](https://github.com/componenta/lock-redis/actions/runs/48994464434)
and [mutation audit](https://github.com/componenta/lock-redis/actions/runs/48994464425)
passed, with 117/122 detected PHP mutants and 20/20 named Lua faults. Those
are baseline results; the changed source needs its own CI result. No merge to
main or release is performed.
