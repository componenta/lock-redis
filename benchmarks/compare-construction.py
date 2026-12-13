#!/usr/bin/env python3
"""Compare RedisLeaseManager construction in isolated PHP CLI processes; no Redis I/O."""
import argparse
import hashlib
import json
import os
import pathlib
import shutil
import statistics
import subprocess

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("baseline", type=pathlib.Path)
parser.add_argument("candidate", type=pathlib.Path)
parser.add_argument("autoload", type=pathlib.Path)
parser.add_argument("--php", default="php")
parser.add_argument("--rounds", type=int, default=9)
parser.add_argument("--iterations", type=int, default=5000)
args = parser.parse_args()
if not 3 <= args.rounds <= 15 or not 100 <= args.iterations <= 20000:
    parser.error("Use 3..15 pairs and 100..20000 constructions per profile batch.")
php = shutil.which(args.php)
if php is None:
    parser.error("PHP executable is unavailable.")

sources = {"baseline": args.baseline.resolve(), "candidate": args.candidate.resolve()}
autoload = args.autoload.resolve(strict=True)
worker = pathlib.Path(__file__).with_name("constructor-sample.php").resolve(strict=True)
profiles = ("default", "prepared")
adapter_prefix = "Componenta\\Lock\\Redis\\"
flags = [
    "-d", "opcache.enable_cli=0", "-d", "opcache.jit=off",
    "-d", "opcache.jit_buffer_size=0", "-d", "pcov.enabled=0",
    "-d", "xdebug.mode=off",
]
environment = dict(os.environ, XDEBUG_MODE="off")


def sha256(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def identities():
    maps = {}
    for name, root in sources.items():
        files = {}
        for folder in ("src", "resources"):
            directory = root / folder
            if not directory.is_dir() or directory.is_symlink():
                raise RuntimeError(f"Missing or symbolic source/resource directory: {directory}")
            for path in sorted(directory.rglob("*")):
                if path.is_symlink():
                    raise RuntimeError(f"Symbolic source/resource entry is unsupported: {path}")
                if path.is_file():
                    files[path.relative_to(root).as_posix()] = sha256(path)
        maps[name] = files
    return maps


before = identities()
required = {"src/RedisLeaseManager.php", "src/Internal/RedisLease.php", "resources/lease.lua"}
if any(not required <= set(files) for files in before.values()):
    raise RuntimeError("Both revisions must contain the complete adapter source and packaged Lua.")
if before["baseline"].keys() != before["candidate"].keys():
    raise RuntimeError("Source/resource file maps differ between revisions.")
if before["baseline"]["resources/lease.lua"] != before["candidate"]["resources/lease.lua"]:
    raise RuntimeError("Constructor comparison requires byte-identical packaged Lua.")
benchmark_files = {str(worker): sha256(worker), str(pathlib.Path(__file__).resolve()): sha256(pathlib.Path(__file__))}


def run(name, mode, profile, count):
    command = [php, *flags, str(worker), str(sources[name]), str(autoload), mode, profile, str(count)]
    completed = subprocess.run(command, capture_output=True, text=True, timeout=30, env=environment)
    if completed.returncode != 0 or completed.stderr.strip():
        raise RuntimeError(f"Constructor sample failed ({name}, {mode}, {profile}):\n"
                           + completed.stderr + completed.stdout)
    row = json.loads(completed.stdout)
    if (row["source"] != str(sources[name]) or row["autoload"] != str(autoload)
            or row["mode"] != mode or row["profile"] != profile):
        raise RuntimeError("Unexpected source, dependency environment or profile measured.")
    count_key = "iterations" if mode == "timing" else "retained_managers"
    if row["result"][count_key] != count:
        raise RuntimeError("Unexpected sample size measured.")
    for symbol, definition in row["loaded_definitions"].items():
        path = pathlib.Path(definition["file"])
        if symbol.lower().startswith(adapter_prefix.lower()):
            relative = path.relative_to(sources[name]).as_posix()
            if before[name].get(relative) != definition["sha256"]:
                raise RuntimeError("Loaded adapter definition does not match the selected source manifest.")
    return row


pairs = []
for index in range(args.rounds):
    order = ("baseline", "candidate") if index % 2 == 0 else ("candidate", "baseline")
    profile_order = profiles if index % 2 == 0 else tuple(reversed(profiles))
    results = {profile: {name: run(name, "timing", profile, args.iterations) for name in order}
               for profile in profile_order}
    pairs.append({"pair": index + 1, "source_order": order, "profile_order": profile_order, "results": results})

memory = {}
for index, count in enumerate((1, 64, 256, 512)):
    order = ("baseline", "candidate") if index % 2 == 0 else ("candidate", "baseline")
    memory[str(count)] = {profile: {name: run(name, "memory", profile, count) for name in order}
                          for profile in profiles}

after = identities()
if after != before:
    raise RuntimeError("Measured source/resource files changed during the comparison.")
if any(sha256(pathlib.Path(path)) != digest for path, digest in benchmark_files.items()):
    raise RuntimeError("Benchmark code changed during the comparison.")
rows = [row for pair in pairs for profile in pair["results"].values() for row in profile.values()]
rows += [row for sample in memory.values() for profile in sample.values() for row in profile.values()]
runtime = rows[0]["runtime"]
if any(row["runtime"] != runtime for row in rows):
    raise RuntimeError("Runtime configuration differs between samples.")
if (runtime["sapi"] != "cli" or runtime["integer_bytes"] != 8
        or runtime["opcache_enable_cli"] not in (False, "", "0")
        or runtime["jit"] not in (False, "", "off", "0", "disable")
        or runtime["jit_buffer_size"] not in (False, "", "0")
        or runtime["pcov_enabled"] not in (False, "", "0")
        or runtime["xdebug_mode"] not in (False, "", "off")
        or runtime["xdebug_mode_environment"] != "off"):
    raise RuntimeError("Expected CLI 64-bit runtime with OPcache CLI, JIT and coverage disabled.")


def dependencies(row):
    return {symbol: definition for symbol, definition in row["loaded_definitions"].items()
            if not symbol.lower().startswith(adapter_prefix.lower())}


dependency_definitions = dependencies(rows[0])
if any(dependencies(row) != dependency_definitions for row in rows):
    raise RuntimeError("Loaded shared dependency definitions differ between samples.")
if any(sha256(pathlib.Path(item["file"])) != item["sha256"] for item in dependency_definitions.values()):
    raise RuntimeError("Shared dependency definitions changed after sampling.")

summary = {}
for profile in profiles:
    first = {name: [pair["results"][profile][name]["result"]["first_construction_ns"] for pair in pairs]
             for name in sources}
    warm = {name: [pair["results"][profile][name]["result"]["ns_per_instance"] for pair in pairs]
            for name in sources}
    summary[profile] = {
        "first_construction_median_ns": {name: statistics.median(values) for name, values in first.items()},
        "warm_median_batch_mean_ns": {name: statistics.median(values) for name, values in warm.items()},
        "warm_paired_candidate_over_baseline": [b / a for a, b in zip(warm["baseline"], warm["candidate"])],
    }

print(json.dumps({
    "scope": "CLI manager construction and retained PHP allocations only; not Redis operation latency, throughput, RSS or a production speed guarantee",
    "first_definition": "First manager in a fresh PHP process after class definitions, executor and namespace inputs are loaded; OS file cache is not flushed",
    "profiles": {"default": "Omit namespace argument", "prepared": "Cycle 16 namespace strings prepared before timing"},
    "warm_definition": "100 unmeasured constructions after first; measured batches include assignment/destruction of the preceding manager, with final destruction outside timing",
    "memory_definition": "One discarded warmup, then retained managers; records warmup retention, increments, total including warmup and allocations after release; includes the retaining PHP array",
    "rounds": args.rounds, "iterations_per_profile_batch": args.iterations,
    "command_prefix": [php, *flags], "environment_overrides": {"XDEBUG_MODE": "off"},
    "runtime": runtime, "autoload": str(autoload),
    "source_sha256_before": before, "source_sha256_after": after,
    "benchmark_sha256": benchmark_files, "shared_definition_identity": dependency_definitions,
    "summary": summary, "timing_pairs": pairs, "memory": memory,
}, indent=2))
