#!/usr/bin/env python3
"""Evaluate every generated PHP mutant and a separate named Lua fault set.

Each mutation runs from a private physical copy. A surviving mutation reaches
a newly started loopback Redis instance, never an externally configured server.
The PHP AST score and the targeted Lua score have separate denominators.
"""
import collections
import concurrent.futures
import contextlib
import json
import os
from pathlib import Path
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
REPORT = ROOT / ".mutation"
PHP = os.environ.get("PHP_BINARY", "php")
CORE = ROOT / "vendor/componenta/lock/src"
CLOCK = ROOT / "vendor/componenta/clock/src"
REDIS = ROOT / "vendor/componenta/redis/src"
if not (CLOCK / "MonotonicReading.php").is_file():
    raise SystemExit("Install the real Clock dependency before auditing.")
ENV = dict(os.environ, XDEBUG_MODE="off", COMPONENTA_LOCK_SRC=str(CORE), COMPONENTA_CLOCK_SRC=str(CLOCK), COMPONENTA_REDIS_SRC=str(REDIS))
ENV.pop("LOCK_REDIS_TEST_PORT", None)
SUMMARY = re.compile(r"^(\d+) cases, (\d+) failures$", re.M)
LUA_FAULTS = [
    ("exclusive ignores existing owners", "if string.sub(member, 1, 1) == 'x' or string.sub(first, 1, 1) == 'x' then return 0 end",
     "if false then return 0 end"),
    ("exclusive ignores shared owners", "if string.sub(member, 1, 1) == 'x' or string.sub(first, 1, 1) == 'x' then return 0 end",
     "if string.sub(first, 1, 1) == 'x' then return 0 end"),
    ("shared ignores exclusive owner", "if string.sub(member, 1, 1) == 'x' or string.sub(first, 1, 1) == 'x' then return 0 end",
     "if string.sub(member, 1, 1) == 'x' then return 0 end"),
    ("shared capacity increased", "local maxTtl, cap, maxInteger = 604800000, 1024, 9007199254740991",
     "local maxTtl, cap, maxInteger = 604800000, 1025, 9007199254740991"),
    ("shared capacity decreased", "local maxTtl, cap, maxInteger = 604800000, 1024, 9007199254740991",
     "local maxTtl, cap, maxInteger = 604800000, 1023, 9007199254740991"),
    ("duplicate reported as contention", "if count > 0 and redis.call('ZSCORE', key, member) then return 4 end",
     "if count > 0 and redis.call('ZSCORE', key, member) then return 0 end"),
    ("no pruning at acquisition", "redis.call('ZREMRANGEBYSCORE', key, '-inf', decimal(now))", "-- no pruning"),
    ("inclusive expiration lost", "if previous <= now then return 0 end", "if previous < now then return 0 end"),
    ("missing owner treated as live", "if not raw then return 0 end", "if not raw then return 1 end"),
    ("renewal extends original deadline", "redis.call('ZADD', key, 'XX', decimal(expiry), member)",
     "redis.call('ZADD', key, 'XX', decimal(previous + ttl), member)"),
    ("release leaves owner", "return redis.call('ZREM', key, member)", "return 1"),
    ("release deletes other owners", "return redis.call('ZREM', key, member)", "return redis.call('ZREMRANGEBYSCORE', key, '-inf', '+inf')"),
    ("inspection reports false loss", "if op == 'held' then return 1 end", "if op == 'held' then return 0 end"),
    ("expire at requested owner instead of maximum", "redis.pcall('PEXPIREAT', key, decimal(latest))", "redis.pcall('PEXPIREAT', key, decimal(expiry))"),
    ("ignore numeric overflow", "if now > maxInteger - ttl then return 3 end", "if false then return 3 end"),
    ("ignore acquisition permission check", "if not grantPermitted('NX') then return 5 end", "-- no permission check"),
    ("ignore renewal permission check", "if not grantPermitted('XX') then return 5 end", "-- no permission check"),
    ("drop acquisition compensation", "redis.pcall('ZREM', key, member)", "-- no compensation"),
    ("drop renewal compensation", "redis.pcall('ZADD', key, 'XX', decimal(previous), member)", "-- no compensation"),
    ("hide post-write failure", "return redis.error_reply('LOCK cannot confirm lease expiry; compensation attempted')", "return 0"),
]


def run(work, command, env, timeout=30):
    with tempfile.TemporaryFile() as output:
        with subprocess.Popen(command, cwd=work, env=env, stdout=output,
                              stderr=subprocess.STDOUT, start_new_session=True) as process:
            try:
                code = process.wait(timeout=timeout)
            except subprocess.TimeoutExpired:
                with contextlib.suppress(ProcessLookupError):
                    os.killpg(process.pid, signal.SIGKILL)
                process.wait(timeout=5)
                code = None
        output.seek(0)
        return code, output.read().decode("utf-8", "replace")


@contextlib.contextmanager
def redis_instance(work):
    # The runner is disposable. Reserve a random loopback port and verify
    # readiness from this child process, not from an unrelated listening server.
    with socket.socket() as reserve:
        reserve.bind(("127.0.0.1", 0))
        port = reserve.getsockname()[1]
    log = work / "redis.log"
    with log.open("w+b") as output:
        process = subprocess.Popen(
            ["redis-server", "--bind", "127.0.0.1", "--port", str(port),
             "--save", "", "--appendonly", "no", "--maxmemory-policy", "noeviction",
             "--dir", str(work), "--loglevel", "notice"],
            stdout=output, stderr=subprocess.STDOUT, cwd=work,
            start_new_session=True,
        )
        try:
            end = time.monotonic() + 5
            while time.monotonic() < end:
                if process.poll() is not None:
                    raise RuntimeError("Private Redis failed to start")
                if "Ready to accept connections" in log.read_text(errors="replace"):
                    break
                time.sleep(0.01)
            else:
                raise RuntimeError("Private Redis readiness timeout")
            yield dict(ENV, LOCK_REDIS_TEST_PORT=str(port))
        finally:
            if process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=5)


def copy_suite(work):
    for directory in ("src", "tests", "resources", "tools"):
        shutil.copytree(ROOT / directory, work / directory)


# Only count a real detected contract violation as a kill. Invalid source,
# timeout, Redis startup, fixture and unexpected runner failures remain in the
# denominator without automatic kill credit.
ASSERTION = re.compile(
    r"^FAIL |assertion failed|"
    r"RuntimeException: (?:Expected |Unexpected contention|Unexpected ACL test outcome|"
    r"Wrong exception|Invalid driver configuration was accepted|"
    r"Preflight opened|Unsafe mode|Invalid timeout dispatched|Valid boundary rejected|"
    r"Disconnected execution opened|Unsafe reconfiguration dispatched|"
    r"An uncertain command was replayed|Mutation failure was swallowed|"
    r"Inherited ownership isolation failed|Fork during executor callback failed|"
    r"Ownership guard damaged valid transport|Corrected native configuration did not recover|"
    r"Preflight reopened|Expected a finite|Worker lost ownership)",
    re.M,
)


def check(work, name, command, env, marker):
    code, output = run(work, command, env)
    if code == 0 and marker(output):
        return "passed", name, output
    if code is None or "timed out" in output.lower() or "timed out waiting" in output.lower():
        return "timeout", name, output
    if code != 0 and (ASSERTION.search(output) or
                      (name == "lua-model" and re.search(r"expected .*?, got |contract invocation failed:", output))):
        return "killed", name, output
    return "execution-error", name, output


def suite(work, language, baseline=False):
    tests = []
    if language == "php" or baseline:
        tests += [
            ("portable", [PHP, "tests/run.php"], lambda s: SUMMARY.findall(s) == [(EXPECTED, "0")]),
            ("fork", [PHP, "tests/fork.php"], lambda s: s.count("PASS ") == 6),
            ("transport-model", [PHP, "tests/transport-model.php"], lambda s: s.count("PASS ") == 10),
        ]
    if language == "lua" or baseline:
        tests.append(("lua-model", ["python3", "tools/run-lua-model.py"],
                      lambda s: "PASS 100000 model operations, 101080 comparisons" in s))
    for name, command, marker in tests:
        outcome = check(work, name, command, ENV, marker)
        if outcome[0] != "passed":
            return outcome
    try:
        with redis_instance(work) as env:
            for file, count in (("redis-integration", 8), ("redis-acl", 2),
                                ("redis-network", 4), ("redis-transport", 4)):
                outcome = check(work, file, [PHP, f"tests/{file}.php"], env,
                                lambda s, n=count: s.count("PASS ") == n)
                if outcome[0] != "passed":
                    return outcome
    except (OSError, RuntimeError) as error:
        return "execution-error", "redis-fixture", str(error)
    return "survived", "all applicable suites", ""


def baseline():
    global EXPECTED
    with tempfile.TemporaryDirectory(prefix="lock-mut-baseline-") as directory:
        work = Path(directory)
        copy_suite(work)
        code, output = run(work, [PHP, "tests/run.php"], ENV)
        found = SUMMARY.findall(output)
        if code != 0 or len(found) != 1 or found[0][1] != "0" or int(found[0][0]) == 0:
            raise SystemExit("Portable baseline failed:\n" + output)
        EXPECTED = found[0][0]
        status, name, output = suite(work, "php", baseline=True)
        if status != "survived":
            raise SystemExit(f"Unmodified isolated baseline failed in {name}:\n{output}")
    print(f"Isolated baseline passed: {EXPECTED} PHP contracts and all diagnostic/real Redis suites", flush=True)


def records():
    doc = json.loads((REPORT / "generated.json").read_text())
    entries = doc["escaped"] + doc["uncovered"]
    total = doc["stats"]["totalMutantsCount"]
    if not entries or len(entries) != total or len({r["id"] for r in entries}) != total:
        raise SystemExit("Incomplete or duplicate generated PHP mutants")
    for record in entries:
        info = record["mutator"]
        path = Path(info["originalFilePath"]).resolve().relative_to(ROOT)
        if path.parts[0] != "src" or path.suffix != ".php":
            raise SystemExit(f"Unexpected mutation path: {path}")
        original = (ROOT / path).read_text()
        mutated = info["mutatedSourceCode"]
        if not mutated.startswith("<?php") or original.strip() == mutated.strip():
            raise SystemExit(f"Invalid or unchanged mutation: {record['id']}")
        yield dict(id=record["id"], language="php", path=path.as_posix(),
                   name=info["mutatorName"], line=info["originalStartLine"],
                   source=mutated, diff=record["diff"])
    path = "resources/lease.lua"
    original = (ROOT / path).read_text()
    for i, (name, before, after) in enumerate(LUA_FAULTS):
        if original.count(before) != 1:
            raise SystemExit(f"Lua mutation seam changed: {name}")
        yield dict(id=f"lua-{i + 1}", language="lua", path=path, name=name,
                   line=original[:original.index(before)].count("\n") + 1,
                   source=original.replace(before, after, 1), diff=f"- {before}\n+ {after}")


def evaluate(record):
    result = {key: value for key, value in record.items() if key != "source"}
    with tempfile.TemporaryDirectory(prefix="lock-mut-") as directory:
        work = Path(directory)
        copy_suite(work)
        target = work / record["path"]
        target.write_text(record["source"], encoding="utf-8")
        if record["language"] == "php":
            code, output = run(work, [PHP, "-l", str(target)], ENV)
            if code != 0:
                return dict(result, status="invalid", suite="lint", output=output[-4000:])
        status, name, output = suite(work, record["language"])
        return dict(result, status=status, suite=name, output=output[-4000:])


def main():
    if not CORE.is_dir() or shutil.which("redis-server") is None:
        raise SystemExit("Install reviewed Composer dependencies and local Redis server first.")
    REPORT.mkdir(exist_ok=True)
    (REPORT / "generated.json").unlink(missing_ok=True)
    baseline()
    subprocess.run([PHP, "vendor/bin/infection", "--dry-run", "--with-uncovered",
                    "--log-verbosity=all", "--no-progress", "--threads=4"],
                   cwd=ROOT, check=True)
    mutants = list(records())
    print(f"Evaluating {len(mutants)} PHP/Lua mutants", flush=True)
    results = []
    with concurrent.futures.ThreadPoolExecutor(max_workers=min(4, os.cpu_count() or 1)) as pool:
        for index, result in enumerate(pool.map(evaluate, mutants), 1):
            results.append(result)
            if result["status"] != "killed":
                print(f"{result['status']}: {result['language']} {result['path']}:{result['line']} {result['name']}\n"
                      f"{result['diff']}\n{result['output'][-500:]}", flush=True)
            if index % 25 == 0:
                print(f"Evaluated {index}/{len(mutants)}", flush=True)
    summaries = {}
    for language in ("php", "lua"):
        subset = [r for r in results if r["language"] == language]
        counts = collections.Counter(r["status"] for r in subset)
        summaries[language] = dict(total=len(subset), counts=dict(counts),
                                   strictScore=100 * counts["killed"] / len(subset))
        print(f"MUTATION {language.upper()} " + json.dumps(summaries[language], sort_keys=True), flush=True)
    (REPORT / "results.json").write_text(json.dumps({"summaries": summaries, "results": results}, indent=2))
    if any(r["status"] in ("execution-error", "timeout") for r in results):
        raise SystemExit("Mutation diagnostics include unclassified errors/timeouts; inspect the full report.")


if __name__ == "__main__":
    main()
