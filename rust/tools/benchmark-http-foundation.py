#!/usr/bin/env python3
"""Compare warm HttpFoundation operations against the pinned PHP sources."""

import argparse
import json
import math
from pathlib import Path
import statistics
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
COMPONENT = Path("src/Symfony/Component/HttpFoundation")

# CLI option, script, expected case count and description in execution order.
GROUPS = {
    "uri-canonical": ("uri-canonical.php", 14,
        "signed URL ordering, form encoding, key rotation and exact expiration."),
    "targeted-cache": ("targeted-cache.php", 16,
        "targeted cache reads, writes and header operations."),
    "request-globals": ("request-globals.php", 12,
        "server globals, body parsing, inherited requests and custom factories."),
    "request-replacements": ("request-replacements.php", 12,
        "subrequest bags, server headers and route format inheritance."),
    "request-creation": ("request-creation.php", 28,
        "initial request bags, header extraction and URI factories."),
    "request-clones": ("request-clones.php", 5,
        "empty, shared, session and header bags, plus the first write to a copy."),
    "request-sessions": ("request-sessions.php", 13,
        "session access, lazy factories and previous-session detection."),
    "session-methods": ("session-methods.php", 8,
        "inherited, named and reference-backed session reads."),
    "session-factories": ("session-factories.php", 5,
        "inherited factories and alternating request subclasses."),
    "session-dispatch": ("session-dispatch.php", 10,
        "first session access, missing sessions and cookie checks."),
    "matcher-reads": ("matcher-reads.php", 24,
        "alternating attribute plans, virtual getters and expression paths."),
    "cache-directives": ("cache-directives.php", 16,
        "raw and computed Cache-Control directives and response flags."),
    "cache-policies": ("cache-policies.php", 40,
        "response caching, dates, validators, Vary and conditional requests."),
    "response-status": ("response-status.php", 17,
        "inherited response predicates, references and redirect targets."),
    "response-assignment": ("response-assignment.php", 16,
        "response status reads, custom phrases and inherited writes."),
    "response-reads": ("response-reads.php", 32,
        "status predicates, response headers, session cookies, JSON and preparation."),
    "request-locales": ("request-locales.php", 11,
        "default and explicit locales on ordinary and inherited requests."),
    "request-render": ("request-render.php", 28,
        "request and header rendering, locale activation and route formats."),
    "request-negotiation": ("request-negotiation.php", 28,
        "language negotiation, safe content, cache directives and conditional headers."),
    "request-paths": ("request-paths.php", 28,
        "request paths, relative URLs and query normalization."),
    "request-json": ("request-json.php", 68,
        "JSON scalar diagnostics, UTF-8 strings and simple escapes."),
    "request-body": ("request-body.php", 25,
        "request body strings, streams, form data and JSON decoding."),
    "request-format-dispatch": ("request-format-dispatch.php", 8,
        "inherited, fresh and cached request and preferred formats."),
    "request-formats": ("request-formats.php", 36,
        "MIME resolution, preferred formats and Accept header lists."),
    "request-network": ("request-network.php", 39,
        "proxy checks, client addresses, schemes, hosts and ports."),
    "request-readers": ("request-readers.php", 20,
        "cached, inherited, alternating and first access to request paths, methods and negotiated lists."),
    "request-override-list": ("request-override-list.php", 11,
        "allowed HTTP method configuration during kernel boot."),
    "request-methods": ("request-methods.php", 20,
        "request method selection and classification."),
    "header-lookups": ("header-lookups.php", 22,
        "request and response header lookups."),
    "parameter-methods": ("parameter-methods.php", 10,
        "parameter maps, inherited readers, missing and present null keys."),
    "bag-reads": ("bag-reads.php", 18,
        "parameter, input and server bag lookups."),
    "request-stack": ("request-stack.php", 12,
        "current, parent and main lookups at four stack depths."),
    "stack-formats": ("stack-formats.php", 6,
        "MIME registration and request stack format resets."),
    "stack-methods": ("stack-methods.php", 16,
        "inherited, aliased and sparse request stacks."),
    "request-stack-lifecycle": ("request-stack-lifecycle.php", 8,
        "stack construction, removal, cloning and nested requests."),
    "request-limits": ("request-rate-limiter.php", 36,
        "request rate limits with zero to 64 sources."),
    "attribute-sizes": ("matcher-attributes.php", 18,
        "ordinary and overridden attribute reads with 1 to 64 distinct rules."),
}


def extract_reference(directory, commit):
    files = subprocess.check_output(
        ["git", "ls-tree", "-r", "--name-only", commit, "--", str(COMPONENT)],
        cwd=ROOT, text=True,
    ).splitlines()
    files = [Path(f) for f in files if f.endswith(".php") and "Tests" not in Path(f).parts]
    # Read blobs without changing the index, checkout or Composer class map.
    data = subprocess.check_output(
        ["git", "cat-file", "--batch"], cwd=ROOT,
        input="".join(f"{commit}:{path}\n" for path in files).encode(),
    )
    for path in files:
        header, data = data.split(b"\n", 1)
        _, kind, length = header.split()
        length = int(length)
        if kind != b"blob" or data[length:length+1] != b"\n":
            raise ValueError(f"Unexpected reference blob for {path}")
        target = directory / path.relative_to(COMPONENT)
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(data[:length])
        data = data[length+1:]
    if data or not (directory / "UrlHelper.php").is_file():
        raise ValueError("Incomplete PHP reference")


def unique_cases(pairs):
    result = dict(pairs)
    if len(result) != len(pairs):
        raise ValueError("Duplicate benchmark result")
    return result


def sample(args, mode, directory, script, preload=None):
    command = [args.php, "-n", "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if mode == "rust":
        command.extend(["-d", f"extension={args.extension}"])
    if preload:
        command.extend(["-d", f"opcache.preload={preload}"])
    command.extend([f"rust/benchmarks/{script}", mode, str(directory), str(args.iterations)])
    result = subprocess.run(command, cwd=ROOT, check=True, capture_output=True, text=True, timeout=120)
    if result.stderr:
        raise RuntimeError(result.stderr)
    return json.loads(result.stdout, object_pairs_hook=unique_cases)


def collect(args, mode, directory, scripts, creation_values, *, preload=None):
    timings = {}
    for script, expected in scripts:
        group = sample(args, mode, directory, script, preload)
        if script == "request-creation.php":
            group, values = group
            if group.keys() != values.keys():
                raise ValueError("Missing request creation results")
            if creation_values is None:
                creation_values = values
            if values != creation_values:
                raise ValueError("Inconsistent request creation results")
        if not isinstance(group, dict) or len(group) != expected or timings.keys() & group.keys():
            raise ValueError(f"Missing or duplicate benchmark cases in {script}")
        for case, ns in group.items():
            if type(ns) not in (int, float) or not math.isfinite(ns) or ns <= 0:
                raise ValueError(f"Invalid timing for {script} case {case}")
        timings.update(group)
    return timings, creation_values


def write_summary(path, commit, rounds, iterations, results):
    slower = [row for row in results if row[2] >= row[1]]
    slower.sort(key=lambda row: row[2] / row[1], reverse=True)
    with path.open("a", encoding="utf-8") as out:
        print("## HttpFoundation performance", file=out)
        print(f"\nThe extension had a lower median in **{len(results) - len(slower)} of {len(results)}** cases.", file=out)
        print(f"PHP reference {commit}, {rounds} rounds of {iterations} operations per backend with OPcache.", file=out)
        print("Shared runner timings vary. Compare the raw samples across rounds before drawing conclusions.", file=out)
        if slower:
            print("\n### Cases without a measured gain\n", file=out)
            print("| Case | PHP (ns) | Rust (ns) | Rust / PHP |", file=out)
            print("| --- | ---: | ---: | ---: |", file=out)
            for name, php, rust in slower:
                print(f"| {name} | {php:.1f} | {rust:.1f} | {rust/php:.2f} |", file=out)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", type=Path, default=ROOT / "rust/target/release" / (
        "libsymfony_rust.dylib" if sys.platform == "darwin" else "libsymfony_rust.so"))
    parser.add_argument("--rounds", type=int, default=7)
    parser.add_argument("--iterations", type=int, default=10000)
    parser.add_argument("--json", type=Path, help="Record the raw samples.")
    parser.add_argument("--summary", type=Path, help="Append a Markdown report of cases without a measured gain.")
    parser.add_argument("--all", action="store_true", help="Run every HttpFoundation benchmark group.")
    for option, (_, _, description) in GROUPS.items():
        parser.add_argument(f"--{option}", action="store_true", help=f"Also compare {description}")
    parser.add_argument("--report-only", action="store_true", help="Report regressions without failing.")
    args = parser.parse_args()
    args.extension = args.extension.resolve(strict=True)
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")
    commit = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    scripts = [("http-foundation.php", 30)]
    for option, (script, count, _) in GROUPS.items():
        if args.all or getattr(args, option.replace("-", "_")):
            scripts.append((script, count))
    samples = {"php": [], "rust": []}
    creation_values = None
    with tempfile.TemporaryDirectory(prefix="symfony-php-reference-") as tmp:
        reference = Path(tmp).resolve()
        extract_reference(reference, commit)
        for index in range(args.rounds):
            for mode in (("rust", "php") if index % 2 else ("php", "rust")):
                directory = reference if mode == "php" else ROOT / COMPONENT
                timings, creation_values = collect(args, mode, directory, scripts, creation_values)
                samples[mode].append(timings)

    cases = list(samples["php"][0])
    if not cases or any(list(row) != cases for group in samples.values() for row in group):
        raise ValueError("Inconsistent benchmark cases")
    if args.json:
        args.json.write_text(json.dumps({"reference": commit, "iterations": args.iterations,
                                       "samples": samples}, indent=2) + "\n")
    print(f"PHP reference {commit}, {args.rounds} rounds of {args.iterations} operations")
    print(f"{'Case':<24} {'PHP ns':>10} {'Rust ns':>10} {'Rust/PHP':>10}")
    results = []
    for case in cases:
        php, rust = [statistics.median(row[case] for row in samples[mode]) for mode in ("php", "rust")]
        print(f"{case:<24} {php:10.1f} {rust:10.1f} {rust/php:10.2f}")
        results.append((case, php, rust))
    if args.summary:
        write_summary(args.summary, commit, args.rounds, args.iterations, results)
    slower = [case for case, php, rust in results if rust >= php]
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
