#!/usr/bin/env python3
"""Compare warm HttpFoundation operations against the pinned PHP sources."""

import argparse
import json
from pathlib import Path
import statistics
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
COMPONENT = Path("src/Symfony/Component/HttpFoundation")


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


def sample(args, mode, directory, script="http-foundation.php"):
    command = [args.php, "-n", "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if mode == "rust":
        command.extend(["-d", f"extension={args.extension}"])
    command.extend([f"rust/benchmarks/{script}", mode, str(directory), str(args.iterations)])
    result = subprocess.run(command, cwd=ROOT, check=True, capture_output=True, text=True, timeout=120)
    if result.stderr:
        raise RuntimeError(result.stderr)
    return json.loads(result.stdout)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", type=Path, default=ROOT / "rust/target/release" / (
        "libsymfony_rust.dylib" if sys.platform == "darwin" else "libsymfony_rust.so"))
    parser.add_argument("--rounds", type=int, default=7)
    parser.add_argument("--iterations", type=int, default=10000)
    parser.add_argument("--json", type=Path, help="Record the raw samples.")
    parser.add_argument("--request-creation", action="store_true",
                        help="Also compare initial request bags, header extraction and URI factories.")
    parser.add_argument("--request-sessions", action="store_true",
                        help="Also compare session access, lazy factories and previous-session detection.")
    parser.add_argument("--session-dispatch", action="store_true",
                        help="Also compare first session access, missing sessions and cookie checks.")
    parser.add_argument("--matcher-reads", action="store_true",
                        help="Also compare alternating attribute plans, virtual getters and expression paths.")
    parser.add_argument("--cache-policies", action="store_true",
                        help="Also compare response caching, dates, validators, Vary and conditional requests.")
    parser.add_argument("--response-reads", action="store_true",
                        help="Also compare status predicates, response headers, session cookies, JSON and preparation.")
    parser.add_argument("--request-render", action="store_true",
                        help="Also compare request and header rendering, locale activation and route formats.")
    parser.add_argument("--request-negotiation", action="store_true",
                        help="Also compare language negotiation, safe content, cache directives and conditional headers.")
    parser.add_argument("--request-paths", action="store_true",
                        help="Also compare request paths, relative URLs and query normalization.")
    parser.add_argument("--request-body", action="store_true",
                        help="Also compare request body strings, streams, form data and JSON decoding.")
    parser.add_argument("--request-formats", action="store_true",
                        help="Also compare MIME resolution, preferred formats and Accept header lists.")
    parser.add_argument("--request-network", action="store_true",
                        help="Also compare proxy checks, client addresses, schemes, hosts and ports.")
    parser.add_argument("--request-methods", action="store_true",
                        help="Also compare request method selection and classification.")
    parser.add_argument("--header-lookups", action="store_true",
                        help="Also compare request and response header lookups.")
    parser.add_argument("--bag-reads", action="store_true",
                        help="Also compare parameter, input and server bag lookups.")
    parser.add_argument("--request-stack", action="store_true",
                        help="Also compare current, parent and main lookups at four stack depths.")
    parser.add_argument("--request-stack-lifecycle", action="store_true",
                        help="Also compare stack construction, removal, cloning and nested requests.")
    parser.add_argument("--request-limits", action="store_true",
                        help="Also compare request rate limits with zero to 64 sources.")
    parser.add_argument("--targeted-cache", action="store_true",
                        help="Also compare targeted cache reads, writes and header operations.")
    parser.add_argument("--attribute-sizes", action="store_true",
                        help="Also compare ordinary and overridden attribute reads with 1 to 64 distinct rules.")
    parser.add_argument("--report-only", action="store_true", help="Report regressions without failing.")
    args = parser.parse_args()
    args.extension = args.extension.resolve(strict=True)
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")
    commit = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    samples = {"php": [], "rust": []}
    creation_values = None
    with tempfile.TemporaryDirectory(prefix="symfony-php-reference-") as tmp:
        reference = Path(tmp).resolve()
        extract_reference(reference, commit)
        for index in range(args.rounds):
            for mode in (("rust", "php") if index % 2 else ("php", "rust")):
                directory = reference if mode == "php" else ROOT / COMPONENT
                timings = sample(args, mode, directory)
                if args.targeted_cache:
                    cache = sample(args, mode, directory, "targeted-cache.php")
                    if len(cache) != 16 or timings.keys() & cache.keys():
                        raise ValueError("Missing or duplicate targeted cache cases")
                    timings.update(cache)
                if args.request_creation:
                    creation, values = sample(args, mode, directory, "request-creation.php")
                    if len(creation) != 28 or creation.keys() != values.keys() or timings.keys() & creation.keys():
                        raise ValueError("Missing or duplicate request creation cases")
                    if creation_values is None:
                        creation_values = values
                    if values != creation_values:
                        raise ValueError("Inconsistent request creation results")
                    timings.update(creation)
                if args.request_sessions:
                    sessions = sample(args, mode, directory, "request-sessions.php")
                    if len(sessions) != 13 or timings.keys() & sessions.keys():
                        raise ValueError("Missing or duplicate request session cases")
                    timings.update(sessions)
                if args.session_dispatch:
                    dispatch = sample(args, mode, directory, "session-dispatch.php")
                    if len(dispatch) != 10 or timings.keys() & dispatch.keys():
                        raise ValueError("Missing or duplicate session dispatch cases")
                    timings.update(dispatch)
                if args.matcher_reads:
                    matches = sample(args, mode, directory, "matcher-reads.php")
                    if len(matches) != 24 or timings.keys() & matches.keys():
                        raise ValueError("Missing or duplicate matcher cases")
                    timings.update(matches)
                if args.cache_policies:
                    policies = sample(args, mode, directory, "cache-policies.php")
                    if len(policies) != 40 or timings.keys() & policies.keys():
                        raise ValueError("Missing or duplicate response cache policy cases")
                    timings.update(policies)
                if args.response_reads:
                    responses = sample(args, mode, directory, "response-reads.php")
                    if len(responses) != 32 or timings.keys() & responses.keys():
                        raise ValueError("Missing or duplicate response cases")
                    timings.update(responses)
                if args.request_render:
                    rendering = sample(args, mode, directory, "request-render.php")
                    if len(rendering) != 28 or timings.keys() & rendering.keys():
                        raise ValueError("Missing or duplicate request rendering cases")
                    timings.update(rendering)
                if args.request_negotiation:
                    negotiation = sample(args, mode, directory, "request-negotiation.php")
                    if len(negotiation) != 28 or timings.keys() & negotiation.keys():
                        raise ValueError("Missing or duplicate request negotiation cases")
                    timings.update(negotiation)
                if args.request_paths:
                    paths = sample(args, mode, directory, "request-paths.php")
                    if len(paths) != 28 or timings.keys() & paths.keys():
                        raise ValueError("Missing or duplicate request path cases")
                    timings.update(paths)
                if args.request_body:
                    body = sample(args, mode, directory, "request-body.php")
                    if len(body) != 25 or timings.keys() & body.keys():
                        raise ValueError("Missing or duplicate request body cases")
                    timings.update(body)
                if args.request_formats:
                    formats = sample(args, mode, directory, "request-formats.php")
                    if len(formats) != 36 or timings.keys() & formats.keys():
                        raise ValueError("Missing or duplicate request format cases")
                    timings.update(formats)
                if args.request_network:
                    network = sample(args, mode, directory, "request-network.php")
                    if len(network) != 39 or timings.keys() & network.keys():
                        raise ValueError("Missing or duplicate request network cases")
                    timings.update(network)
                if args.request_methods:
                    methods = sample(args, mode, directory, "request-methods.php")
                    if len(methods) != 20 or timings.keys() & methods.keys():
                        raise ValueError("Missing or duplicate request method cases")
                    timings.update(methods)
                if args.header_lookups:
                    fields = sample(args, mode, directory, "header-lookups.php")
                    if len(fields) != 22 or timings.keys() & fields.keys():
                        raise ValueError("Missing or duplicate header lookup cases")
                    timings.update(fields)
                if args.bag_reads:
                    reads = sample(args, mode, directory, "bag-reads.php")
                    if len(reads) != 18 or timings.keys() & reads.keys():
                        raise ValueError("Missing or duplicate bag read cases")
                    timings.update(reads)
                if args.request_stack:
                    stack = sample(args, mode, directory, "request-stack.php")
                    if len(stack) != 12 or timings.keys() & stack.keys():
                        raise ValueError("Missing or duplicate request stack cases")
                    timings.update(stack)
                if args.request_stack_lifecycle:
                    lifecycle = sample(args, mode, directory, "request-stack-lifecycle.php")
                    if len(lifecycle) != 8 or timings.keys() & lifecycle.keys():
                        raise ValueError("Missing or duplicate request stack lifecycle cases")
                    timings.update(lifecycle)
                if args.request_limits:
                    limits = sample(args, mode, directory, "request-rate-limiter.php")
                    if len(limits) != 36 or timings.keys() & limits.keys():
                        raise ValueError("Missing or duplicate rate limiter cases")
                    timings.update(limits)
                if args.attribute_sizes:
                    sizes = sample(args, mode, directory, "matcher-attributes.php")
                    if len(sizes) != 18 or timings.keys() & sizes.keys():
                        raise ValueError("Missing or duplicate attribute size cases")
                    timings.update(sizes)
                samples[mode].append(timings)

    cases = list(samples["php"][0])
    if not cases or any(list(row) != cases for group in samples.values() for row in group):
        raise ValueError("Inconsistent benchmark cases")
    if args.json:
        args.json.write_text(json.dumps({"reference": commit, "iterations": args.iterations,
                                       "samples": samples}, indent=2) + "\n")
    print(f"PHP reference {commit}, {args.rounds} rounds of {args.iterations} operations")
    print(f"{'Case':<24} {'PHP ns':>10} {'Rust ns':>10} {'Rust/PHP':>10}")
    slower = []
    for case in cases:
        php, rust = [statistics.median(row[case] for row in samples[mode]) for mode in ("php", "rust")]
        print(f"{case:<24} {php:10.1f} {rust:10.1f} {rust/php:10.2f}")
        if rust >= php:
            slower.append(case)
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
