"""Measure a routed POST through EventDispatcher and HttpFoundation together."""

import argparse
import importlib.util
import json
from pathlib import Path
import statistics
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
COMPONENTS = Path("src/Symfony/Component")
CASES = ["item", "list", "float", "invalid"]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    library = "libsymfony_rust.dylib" if sys.platform == "darwin" else "libsymfony_rust.so"
    parser.add_argument("--extension", type=Path, default=ROOT / "rust/target/release" / library)
    parser.add_argument("--rounds", type=int, default=11)
    parser.add_argument("--iterations", type=int, default=2500)
    parser.add_argument("--json", type=Path, help="Record the raw samples.")
    args = parser.parse_args()
    args.extension = args.extension.resolve(strict=True)
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")

    # Use the component runner for identical PHP options and timing validation.
    spec = importlib.util.spec_from_file_location("http_bench", Path(__file__).with_name("benchmark-http-foundation.py"))
    bench = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(bench)
    commit = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    samples = {"php": [], "rust": []}
    with tempfile.TemporaryDirectory(prefix="symfony-json-reference-") as tmp:
        reference = Path(tmp).resolve()
        bench.extract_reference(reference / "HttpFoundation", commit)
        events = reference / "EventDispatcher"
        events.mkdir()
        for filename in ("EventDispatcherInterface.php", "EventDispatcher.php"):
            source = subprocess.check_output(["git", "show", f"{commit}:{COMPONENTS}/EventDispatcher/{filename}"], cwd=ROOT)
            (events / filename).write_bytes(source)
        for index in range(args.rounds):
            for mode in (("rust", "php") if index % 2 else ("php", "rust")):
                directory = reference if mode == "php" else ROOT / COMPONENTS
                row, _ = bench.collect(args, mode, directory, [("json-controller.php", len(CASES))], None)
                if list(row) != CASES:
                    raise ValueError(f"Unexpected {mode} controller cases")
                samples[mode].append(row)

    if args.json:
        args.json.write_text(json.dumps({"reference": commit, "iterations": args.iterations,
                                        "samples": samples}, indent=2) + "\n")
    print(f"PHP reference {commit}, {args.rounds} rounds of {args.iterations} requests")
    print(f"{'Case':<12} {'PHP us':>10} {'Rust us':>10} {'Rust/PHP':>10}")
    slower = []
    for case in CASES:
        php, rust = [statistics.median(row[case] for row in samples[mode]) / 1000 for mode in ("php", "rust")]
        print(f"{case:<12} {php:10.2f} {rust:10.2f} {rust/php:10.2f}")
        if rust >= php:
            slower.append(case)
    if slower:
        print("Cases without a measured gain: " + ", ".join(slower))
        return 1
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except subprocess.CalledProcessError as error:
        sys.exit(f"Benchmark command failed: {error.stdout or ''}{error.stderr or ''}")
