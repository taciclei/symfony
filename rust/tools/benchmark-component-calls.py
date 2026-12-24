#!/usr/bin/env python3
"""Measure public calls on pinned PHP and on the branch with and without Rust."""

import argparse
import json
import math
from pathlib import Path
import statistics
import subprocess
import tarfile
import tempfile


ROOT = Path(__file__).resolve().parents[2]
SOURCE = Path("src/Symfony/Component")
GROUPS = {
    "dispatcher": ("EventDispatcher", [
        "singleListener", "compiledListener", "compiledFourListeners",
        "compiledStoppable", "compiledStopped", "compiledEmpty",
    ]),
    "container": ("DependencyInjection", ["sharedService"]),
    "foundation": ("HttpFoundation", [
        "sessionAttributeGet", "ipSubnetHit", "ipSubnetMiss", "privateRanges",
        "streamJson1000", "streamJsonNumbers1000", "streamJsonStrings1000", "streamJsonEmptyArrays1000",
        "streamJsonNested1000", "streamJsonMap1000", "streamJsonText1000", "streamJsonObjects1000",
        "responseHeaders", "responseMultiHeaders", "responseCookies", "eventStreamEmpty", "eventStreamThree",
        "parameterHookedArray", "parameterHookedError", "duplicateSubclass", "duplicateFileError",
    ]),
}


def measure(args, group, directory, mode):
    options = ["-n", "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if mode == "rust":
        options += ["-d", f"extension={args.extension}"]
    command = [args.php, *options, str(ROOT / "rust/benchmarks/component-calls.php"),
               mode, str(directory), group, str(args.iterations)]
    result = subprocess.run(command, cwd=ROOT, capture_output=True, text=True, timeout=120, check=True)
    row = json.loads(result.stdout)
    if (result.stderr or list(row) != GROUPS[group][1]
            or not all(type(v) in (int, float) and math.isfinite(v) and v > 0 for v in row.values())):
        raise ValueError(f"Unexpected {mode} {group} output: {result}")
    return row


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--iterations", type=int, default=10000)
    parser.add_argument("--rounds", type=int, default=11)
    parser.add_argument("--group", choices=GROUPS, required=True)
    parser.add_argument("--report-only", action="store_true")
    parser.add_argument("--json", type=Path)
    args = parser.parse_args()
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Choose at least three rounds and one iteration.")
    args.extension = args.extension.resolve(strict=True)
    revision = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    samples = {"php": [], "fallback": [], "rust": []}
    with tempfile.TemporaryDirectory(prefix="sf-public-calls-") as tmp:
        directory = Path(tmp).resolve()
        archive = directory / "source.tar"
        subprocess.run(["git", "archive", "-o", str(archive), revision, str(SOURCE / GROUPS[args.group][0])],
                       check=True, cwd=ROOT)
        with tarfile.open(archive) as source:
            source.extractall(directory, filter="data")
        for index in range(args.rounds):
            for mode in reversed(samples) if index % 2 else samples:
                path = (directory if mode == "php" else ROOT) / SOURCE
                samples[mode].append(measure(args, args.group, path, mode))
    if args.json:
        args.json.write_text(json.dumps({"reference": revision, "iterations": args.iterations, "samples": samples}))
    slower = []
    for key in GROUPS[args.group][1]:
        php, fallback, rust = [statistics.median(row[key] for row in group) for group in samples.values()]
        print(f"{key} PHP {php:.2f} ns, branch PHP {fallback:.2f} ns, Rust {rust:.2f} ns")
        if rust >= php:
            slower.append(key)
    if slower and not args.report_only:
        raise SystemExit("No reduction in median time for " + ", ".join(slower))


if __name__ == "__main__":
    main()
