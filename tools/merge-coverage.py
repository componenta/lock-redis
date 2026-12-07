#!/usr/bin/env python3
"""Merge actual Xdebug line statuses from isolated CLI test processes."""
import json
import sys
from pathlib import Path

source = (Path(__file__).resolve().parents[1] / "src").resolve()
directory = Path(sys.argv[1])
reports = sorted(directory.glob("hits-*"))
if not reports:
    raise SystemExit("No Xdebug coverage reports")
merged = {}
for report in reports:
    for name, lines in json.loads(report.read_text()).items():
        path = Path(name).resolve()
        if not path.is_relative_to(source):
            raise SystemExit(f"Unexpected coverage path: {path}")
        target = merged.setdefault(path.relative_to(source).as_posix(), {})
        for line, status in lines.items():
            if not isinstance(status, int) or status not in (-2, -1) and status <= 0:
                raise SystemExit(f"Invalid line status: {status}")
            # Any executed or known executable line wins over a dead-line marker.
            target[line] = max(target.get(line, -2), status)

expected = {p.relative_to(source).as_posix() for p in source.rglob("*.php")}
# The executor interface declares only a method signature and has no behavior.
declarations_only = {"RedisScriptExecutorInterface.php"}
missing = expected - merged.keys() - declarations_only
if missing:
    raise SystemExit(f"No execution evidence for production files: {sorted(missing)}")
covered = total = 0
for name, lines in sorted(merged.items()):
    executable = {int(line): status for line, status in lines.items() if status != -2}
    hits = sum(status > 0 for status in executable.values())
    covered += hits
    total += len(executable)
    if executable:
        print(f"{name}: {hits}/{len(executable)} lines; missed: "
              f"{sorted(line for line, status in executable.items() if status < 0)}")
if total == 0:
    raise SystemExit("Empty executable-line denominator")
print(f"PHP LINE COVERAGE: {covered}/{total} ({100 * covered / total:.2f}%), {len(reports)} process reports")
print("Scope: instrumented PHP source only; excludes Lua, dead lines and non-executable declarations.")
