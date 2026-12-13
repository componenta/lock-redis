# Redis lease manager constructor comparison

This benchmark compares complete baseline and candidate adapter trees using
one installed Composer dependency environment. It measures construction only;
the external executor throws if any constructor calls it. There are no lease
operation checks or real Redis connections in this benchmark.

## Run

Use a baseline source snapshot and the candidate checkout with the same
installed dependency environment. Avoid concurrent test or benchmark workloads:

```sh
git worktree add --detach ../lock-redis-before b771c570772e3c8e1cef310fff79c0e7bc2cef11
python3 benchmarks/compare-construction.py \
  ../lock-redis-before . vendor/autoload.php \
  --php php --rounds 9 --iterations 5000 > constructor-results.json
```

Paths to baseline and candidate must each include their complete `src/` and
`resources/` directories. The two trees must have the same file map and identical
`resources/lease.lua` bytes. Revision selection belongs to the caller; record
the exact baseline commit and how the candidate tree was made alongside the
result. This benchmark does not update dependencies or fetch source.

Each pair alternates which revision runs first. The default and prepared
profiles run in separate fresh PHP processes, with the profile order also
alternating. Defaults are nine pairs and 5,000 measured constructions per
profile per revision. All raw timing rows and execution orders are retained.

## Measurement definitions

- **First manager:** constructed after parsing the relevant class/interface
  definitions, preparing the external executor and namespace strings. The
  measurement includes construction and argument expansion, while destruction
  is outside it. No previous manager exists in this process. This is not a cold
  OS filesystem sample: the operating-system file cache is not flushed, and
  source hashing reads the Lua file before the comparison.
- **Warm constructors:** first construction is followed by 100 unmeasured
  constructions. Measured batches omit the namespace argument for `default`,
  or cycle through 16 strings prepared outside timing for `prepared`. Namespace
  validation and creation of each manager's real keyspace remain inside the
  constructor. Batches include reassignment and destruction of the preceding
  manager; the final manager's destruction is outside the measured interval.
- **Memory:** every sample uses a fresh process, one discarded warmup and then
  1, 64, 256 or 512 retained real managers. Both namespace profiles are sampled.
  Deltas start after definitions, executor, namespace strings and provenance
  metadata are loaded, so their setup cost is excluded. Absolute allocation
  readings are also retained in the result.
  The result separately records warmup retention, the retained increment, the
  total including warmup, and allocations after releasing the retained array.
  These are `memory_get_usage(false)` readings, including PHP array overhead;
  they are not process RSS or a proof of absence of memory leaks.

OPcache CLI, JIT, PCOV and Xdebug modes are explicitly disabled for every
subprocess. The JSON records the command flags and actual PHP runtime settings.
`XDEBUG_MODE=off` is the only explicit environment override; other environment
contents are not copied into the report.

## Source selection and limits

The worker rejects adapter symbols loaded before revision selection, including
symbols loaded by Composer's bootstrap. Its prepended source map handles every
adapter autoload request. A missing file mapping fails immediately. After
requiring a mapped file, it checks that the requested class, interface or trait
exists without invoking autoload, and that its reflection filename matches the
selected path. An incomplete mapped file therefore cannot silently fall back
to the installed adapter. This is a provenance guard for trusted source trees,
not a sandbox for arbitrary PHP code.

The comparison records all source/resource file hashes before and after the
run, requires matching file maps and unchanged Lua, checks benchmark-file
stability, and records the physical files and hashes of the loaded adapter and
shared dependency definitions. The dependency package revision/pin audit
remains separate project evidence; the recorded definitions are not a claim
that every transitive package file has been independently audited.

There are no pass/fail thresholds for elapsed time or ratios. The median of
batch means summarizes the raw samples; it is not a confidence interval or a
production latency promise. These results cannot establish improvement in
Redis `EVAL`, lease acquisition, renewal, release or network throughput. A
typical caller that constructs one manager and reuses it may see no practical
benefit. Cached script bytes remain until the PHP execution ends, including
after the managers are released; long-lived workers must restart on package
updates.

The [verification record](../docs/verification.md#shared-lease-script-construction--2026-12-13)
records an executed comparison and its acceptance limits. The benchmark has no
timing threshold and does not change the existing test or CI gates.
