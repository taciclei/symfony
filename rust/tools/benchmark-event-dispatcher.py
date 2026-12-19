#!/usr/bin/env python3
"""Compare warm EventDispatcher operations against the pinned PHP sources."""

import argparse
import json
import math
from pathlib import Path
import statistics
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
COMPONENT = Path("src/Symfony/Component/EventDispatcher")
CASES = ["empty", "missing", "absent", "argument", "present"] + [
    f"{operation} {width}" for width in (1, 4, 16)
    for operation in ("dispatch", "stoppable", "stopped", "has", "get", "priority")
]


def sample(args, mode, directory):
    command = [args.php, "-n", "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if mode == "rust":
        command.extend(["-d", f"extension={args.extension}"])
    command.extend(["rust/benchmarks/event-dispatcher.php", mode, str(directory), str(args.iterations)])
    result = subprocess.run(command, cwd=ROOT, check=True, capture_output=True, text=True, timeout=120)
    if result.stderr:
        raise RuntimeError(result.stderr)
    pairs = json.loads(result.stdout, object_pairs_hook=list)
    if [name for name, _ in pairs] != CASES:
        raise ValueError(f"Unexpected {mode} benchmark cases")
    for name, ns in pairs:
        if type(ns) not in (int, float) or not math.isfinite(ns) or ns <= 0:
            raise ValueError(f"Invalid timing for {mode} case {name}")
    return dict(pairs)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    library = "libsymfony_rust.dylib" if sys.platform == "darwin" else "libsymfony_rust.so"
    parser.add_argument("--extension", type=Path, default=ROOT / "rust/target/release" / library)
    parser.add_argument("--rounds", type=int, default=7)
    parser.add_argument("--iterations", type=int, default=10000)
    parser.add_argument("--json", type=Path, help="Record the raw samples.")
    parser.add_argument("--summary", type=Path, help="Append a Markdown report.")
    parser.add_argument("--report-only", action="store_true", help="Report regressions without failing.")
    args = parser.parse_args()
    args.extension = args.extension.resolve(strict=True)
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")
    commit = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    samples = {"php": [], "rust": []}
    with tempfile.TemporaryDirectory(prefix="symfony-events-reference-") as tmp:
        reference = Path(tmp).resolve()
        for filename in ("EventDispatcherInterface.php", "EventDispatcher.php", "GenericEvent.php"):
            source = subprocess.check_output(["git", "show", f"{commit}:{COMPONENT}/{filename}"], cwd=ROOT)
            (reference / filename).write_bytes(source)
        for index in range(args.rounds):
            for mode in (("rust", "php") if index % 2 else ("php", "rust")):
                samples[mode].append(sample(args, mode, reference if mode == "php" else ROOT / COMPONENT))

    if args.json:
        args.json.write_text(json.dumps({"reference": commit, "iterations": args.iterations,
                                        "samples": samples}, indent=2) + "\n")
    slower = []
    rows = []
    for case in CASES:
        php, rust = [statistics.median(row[case] for row in samples[mode]) for mode in ("php", "rust")]
        if rust >= php:
            slower.append(case)
        rows.append(f"| {case} | {php:.1f} | {rust:.1f} | {rust/php:.2f} |")
    report = "\n".join([
        "## EventDispatcher performance", "",
        f"Lower native median in **{len(CASES) - len(slower)} of {len(CASES)}** cases.",
        f"PHP reference {commit}, {args.rounds} rounds of {args.iterations} operations per backend with OPcache.",
        "Shared runners are noisy. Check the raw samples before drawing conclusions.", "",
        "| Case | PHP (ns) | Rust (ns) | Rust / PHP |", "| --- | ---: | ---: | ---: |", *rows, "",
    ])
    print(report)
    if args.summary:
        with args.summary.open("a", encoding="utf-8") as out:
            print(report, file=out)
    if slower:
        print("Cases without a measured gain: " + ", ".join(slower))
        if not args.report_only:
            return 1
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except subprocess.CalledProcessError as error:
        sys.exit(f"Benchmark command failed: {error.stdout or ''}{error.stderr or ''}")
