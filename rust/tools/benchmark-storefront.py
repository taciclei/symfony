#!/usr/bin/env python3
"""Time one complete Doctrine and Twig product page per local FastCGI exchange."""

import argparse
import contextlib
import hashlib
import json
import math
from pathlib import Path
import platform
import runpy
import shutil
import sqlite3
import statistics
import subprocess
import tempfile
import time


ROOT = Path(__file__).resolve().parents[2]
TOOLS = ROOT / "rust/tools"
PAGE = ROOT / "rust/benchmarks/storefront.php"
BUNDLE = runpy.run_path(str(TOOLS / "benchmark-bundle.py"))
MODES = BUNDLE["MODES"]
EXPECTED = "<p>BOOKS · A&amp;B &lt;1&gt;</p>".encode()


def seed(path):
    with contextlib.closing(sqlite3.connect(path)) as db:
        db.executescript("""
            CREATE TABLE category (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
            CREATE TABLE product (id INTEGER PRIMARY KEY, category_id INTEGER NOT NULL, name TEXT NOT NULL);
            INSERT INTO category VALUES (1, 'books');
            INSERT INTO product VALUES (1, 1, 'A&B <1>');
        """)


def verify(reply, pid):
    status, headers, body, errors = reply
    if status != 200 or errors or body.rstrip(b"\r\n") != EXPECTED:
        raise RuntimeError(f"Invalid storefront response {status} {errors[:256]} {body[:256]!r}")
    fields = {}
    for line in headers:
        name, _, value = line.partition(b":")
        fields[name.lower()] = value.strip()
    if fields.get(b"content-type", b"").split(b";")[0] != b"text/html":
        raise RuntimeError("Expected an HTML page.")
    actual = int(fields.get(b"x-storefront-worker", b"0"))
    if actual <= 0 or pid is not None and actual != pid:
        raise RuntimeError("Missing or restarted PHP-FPM worker.")
    return actual


def rss_kib(pid):
    value = int(subprocess.check_output(["ps", "-p", str(pid), "-o", "rss="], text=True))
    if value <= 0:
        raise RuntimeError("Invalid worker RSS.")
    return value


def sample(exchange, address, params, pid, count, rate):
    # Keep both the full client time and any delay relative to the intended schedule.
    durations = []
    delays = []
    start = time.perf_counter_ns()
    for index in range(count):
        if rate:
            target = start + index * 1_000_000_000 // rate
            remaining = target - time.perf_counter_ns()
            if remaining > 0:
                time.sleep(remaining / 1e9)
        before = time.perf_counter_ns()
        reply = exchange(address, params)
        end = time.perf_counter_ns()
        pid = verify(reply, pid)
        durations.append(end - before)
        if rate:
            delays.append(end - target)
    elapsed = end - start
    return pid, {"duration_ns": durations, "scheduled_ns": delays, "elapsed_ns": elapsed, "rss_kib": rss_kib(pid)}


def measure(apps, args):
    exchange = runpy.run_path(str(TOOLS / "test-event-dispatcher-lifecycle.py"))["exchange"]
    cache_state = runpy.run_path(str(TOOLS / "test-bundle-install.py"))["cache_state"]
    snapshots = {m: cache_state(apps[m]) for m in MODES}
    params = {m: {
        "SCRIPT_FILENAME": apps[m] / "index.php", "SCRIPT_NAME": "/index.php", "REQUEST_METHOD": "GET",
        "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "localhost", "SERVER_PORT": "80",
        "HTTP_HOST": "localhost", "REQUEST_URI": "/products/1", "REMOTE_ADDR": "127.0.0.1",
        "BENCH_BACKEND": m, "BENCH_PRELOAD": "preload" if args.preload else "normal",
    } for m in MODES}
    pids = {}
    samples = {phase: {m: [] for m in MODES} for phase in ("serial", "steady")}
    with contextlib.ExitStack() as stack:
        addresses = {m: stack.enter_context(BUNDLE["worker"](apps[m], m, args)) for m in MODES}
        for m in MODES:
            pids[m], _ = sample(exchange, addresses[m], params[m], None, 15, 0)
        for i in range(args.rounds):
            for phase, count, rate in (("serial", args.requests, 0), ("steady", 50 * args.seconds, 50)):
                for m in reversed(MODES) if i % 2 else MODES:
                    _, result = sample(exchange, addresses[m], params[m], pids[m], count, rate)
                    samples[phase][m].append(result)
    if any(cache_state(apps[m]) != snapshots[m] for m in MODES):
        raise RuntimeError("The production cache changed during measurement.")
    return samples, pids


def percentile(values, fraction):
    return sorted(values)[math.ceil(len(values) * fraction) - 1]


def summarize(samples):
    summary = {}
    for mode in MODES:
        runs = samples["serial"][mode]
        steady = samples["steady"][mode]
        times = [v for row in steady for v in row["duration_ns"]]
        scheduled = [v for row in steady for v in row["scheduled_ns"]]
        summary[mode] = {
            "serial_requests_per_second": statistics.median(len(r["duration_ns"]) * 1e9 / r["elapsed_ns"] for r in runs),
            "p50_ms": percentile(times, .5) / 1e6,
            "p95_ms": percentile(times, .95) / 1e6,
            "scheduled_p95_ms": percentile(scheduled, .95) / 1e6,
            "over_20ms": sum(v > 20_000_000 for v in scheduled),
            "worker_rss_mib": statistics.median(row["rss_kib"] for row in steady) / 1024,
        }
    return summary


def regressions(summary):
    php, rust = (summary[m] for m in MODES)
    problems = []
    if rust["serial_requests_per_second"] <= php["serial_requests_per_second"]:
        problems.append("serial_requests_per_second")
    for name in ("p50_ms", "p95_ms", "worker_rss_mib"):
        if rust[name] >= php[name]:
            problems.append(name)
    if rust["over_20ms"] > php["over_20ms"]:
        problems.append("over_20ms")
    return problems


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--php", default="php")
    parser.add_argument("--fpm", default="php-fpm")
    parser.add_argument("--composer", default="composer")
    parser.add_argument("--preload", action="store_true")
    parser.add_argument("--rounds", type=int, default=5)
    parser.add_argument("--requests", type=int, default=500, help="Serial requests per round and backend")
    parser.add_argument("--seconds", type=int, default=5, help="Seconds at 50 requests/s per round and backend")
    parser.add_argument("--require-gain", action="store_true", help="Fail on a missed throughput, latency or memory target")
    parser.add_argument("--json", type=Path)
    args = parser.parse_args()
    if args.rounds < 3 or min(args.requests, args.seconds) < 1:
        parser.error("Use at least three rounds with positive request counts and durations.")
    for name in ("php", "fpm", "composer"):
        binary = shutil.which(getattr(args, name))
        if not binary:
            parser.error(f"Missing executable for --{name}")
        setattr(args, name, str(Path(binary).resolve()))
    args.extension = args.extension.resolve(strict=True)
    revisions = {
        "php": json.loads((ROOT / "rust/baseline.json").read_text())["commit"],
        "rust": subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip(),
    }
    with tempfile.TemporaryDirectory(prefix="sf-store-") as tmp:
        root = Path(tmp).resolve()
        seed(root / "catalog.sqlite")
        apps = {}
        for m in MODES:
            apps[m] = app = BUNDLE["install"](root / m, revisions[m], m, args)
            BUNDLE["cli"](app, m, "cold", argparse.Namespace(**vars(args), iterations=1))
            shutil.copyfile(PAGE, app / "index.php")
            shutil.copyfile(root / "catalog.sqlite", app / "catalog.sqlite")
        samples, pids = measure(apps, args)
    summary = summarize(samples)
    report = {
        "revisions": revisions, "system": platform.platform(),
        "fpm": subprocess.check_output([args.fpm, "-v"], text=True).splitlines()[0],
        "extension_sha256": hashlib.sha256(args.extension.read_bytes()).hexdigest(),
        "preload": args.preload, "rounds": args.rounds, "requests": args.requests,
        "steady_seconds": args.seconds, "steady_rate": 50, "workers": pids,
        "summary": summary, "missed_targets": regressions(summary), "samples": samples,
    }
    if args.json:
        args.json.write_text(json.dumps(report, indent=2, allow_nan=False) + "\n")
    print(json.dumps(summary, indent=2, allow_nan=False))
    if report["missed_targets"]:
        print("Missed targets: " + ", ".join(report["missed_targets"]))
        if args.require_gain:
            raise SystemExit(1)


if __name__ == "__main__":
    main()
