#!/usr/bin/env python3
"""Compare exact pre-migration and migrated Lock adapters on a disposable Redis."""
import json
import math
import pathlib
import statistics
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parents[1]
FIELDS = ("latencies_ns", "acquire_ns", "held_ns", "renew_ns", "release_ns")
ROUNDS = 5
SAMPLES = 300


def run(variant, owners):
    source = ROOT / (".integration-lock-baseline/src" if variant == "baseline" else "src")
    result = subprocess.run(
        ["php", str(ROOT / "benchmarks/redis-migration-roundtrip.php"),
         variant, str(source), str(owners), str(SAMPLES)],
        capture_output=True, text=True, timeout=120, cwd=ROOT,
    )
    if result.returncode != 0:
        print(result.stderr, file=sys.stderr)
        print(result.stdout, file=sys.stderr)
        raise RuntimeError(f'Benchmark worker failed: {variant}, {owners}, exit {result.returncode}')
    row = json.loads(result.stdout)
    if row["variant"] != variant or row["profile"] != owners:
        raise RuntimeError("Unexpected benchmark identity")
    for field in FIELDS:
        if len(row[field]) != SAMPLES or any(x <= 0 for x in row[field]):
            raise RuntimeError("Incomplete benchmark sample set")
    return row


def percentile(values, p):
    return sorted(values)[math.ceil(len(values) * p) - 1] / 1000


def summary(rows, field):
    return {f"p{int(p*100)}_us": round(statistics.median(
        percentile(row[field], p) for row in rows), 3) for p in (0.50, 0.95, 0.99)}


report = {"rounds": ROUNDS, "cycles_per_round": SAMPLES, "profiles": []}
for owners in (0, 32, 1023):
    runs = {"baseline": [], "shared": []}
    ratios = []
    for index in range(ROUNDS):
        order = ("baseline", "shared") if index % 2 == 0 else ("shared", "baseline")
        pair = {}
        for variant in order:
            pair[variant] = run(variant, owners)
            runs[variant].append(pair[variant])
        ratios.append(statistics.mean(pair["shared"]["latencies_ns"])
                      / statistics.mean(pair["baseline"]["latencies_ns"]))
    report["profiles"].append({
        "preexisting_shared_owners": owners,
        "measured_cycles_per_variant": ROUNDS * SAMPLES,
        "baseline": {field: summary(runs["baseline"], field) for field in FIELDS},
        "shared": {field: summary(runs["shared"], field) for field in FIELDS},
        "median_paired_mean_latency_ratio": round(statistics.median(ratios), 4),
        "paired_mean_latency_ratios": [round(x, 4) for x in ratios],
    })
print(json.dumps(report, indent=2))
if len(sys.argv) > 1:
    pathlib.Path(sys.argv[1]).write_text(json.dumps(report, indent=2) + "\n")
