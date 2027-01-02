#!/usr/bin/env python3
"""Measure the public calls of JSON APIs on pinned PHP and on the branch with and without Rust."""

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
GROUPS = ("serializer", "validator", "yaml", "property", "json-path", "json-streamer", "mime", "error", "object-mapper", "uid", "http")
COMPONENTS = ("ErrorHandler", "HttpFoundation", "HttpKernel", "JsonPath", "JsonStreamer", "Messenger", "Mime", "ObjectMapper", "PropertyAccess", "PropertyInfo", "Serializer", "TypeInfo", "Uid", "Validator", "Yaml")


def measure(args, directory, mode):
    options = ["-n", "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if mode == "rust":
        options += ["-d", f"extension={args.extension}"]
    command = [args.php, *options, str(ROOT / "rust/benchmarks/api-calls.php"),
               mode, str(directory), args.group, str(args.iterations)]
    result = subprocess.run(command, cwd=ROOT, capture_output=True, text=True, timeout=300)
    if result.returncode or result.stderr:
        raise SystemExit(f"{mode} {args.group} failed:\n{result.stdout}{result.stderr}")
    data = json.loads(result.stdout)
    if not data["timings"] or not all(math.isfinite(value) and value > 0 for value in data["timings"].values()):
        raise SystemExit(f"Unexpected {mode} {args.group} output: {result.stdout}")
    return data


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
    outputs = None
    with tempfile.TemporaryDirectory(prefix="sf-api-calls-") as tmp:
        directory = Path(tmp).resolve()
        archive = directory / "source.tar"
        subprocess.run(["git", "archive", "-o", str(archive), revision, *(str(SOURCE / name) for name in COMPONENTS)],
                       check=True, cwd=ROOT)
        with tarfile.open(archive) as source:
            source.extractall(directory, filter="data")
        for index in range(args.rounds):
            for mode in reversed(samples) if index % 2 else samples:
                data = measure(args, (directory if mode == "php" else ROOT) / SOURCE, mode)
                outputs = outputs or data["outputs"]
                if data["outputs"] != outputs:
                    raise SystemExit(f"{mode} {args.group} gives other results: {data['outputs']}, not {outputs}")
                samples[mode].append(data["timings"])
    if args.json:
        args.json.write_text(json.dumps({"reference": revision, "iterations": args.iterations, "samples": samples}))
    slower = []
    for key in samples["php"][0]:
        php, fallback, rust = [statistics.median(row[key] for row in rows) for rows in samples.values()]
        print(f"{key} PHP {php:.0f} ns, branch PHP {fallback:.0f} ns, Rust {rust:.0f} ns")
        if rust >= php:
            slower.append(key)
    if slower and not args.report_only:
        raise SystemExit("No reduction in median time for " + ", ".join(slower))


if __name__ == "__main__":
    main()
