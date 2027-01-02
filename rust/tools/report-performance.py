#!/usr/bin/env python3
"""Refresh selected Symfony timings and render the checked-in performance report."""

import argparse
from collections import defaultdict
from datetime import datetime, timezone
import json
import math
from pathlib import Path
import re
import statistics
import subprocess
import sys
import tempfile
from typing import NamedTuple


ROOT = Path(__file__).resolve().parents[2]
RUST = ROOT / "rust"
DATA = RUST / "performance"
REPORT = RUST / "PERFORMANCE.md"
BASELINE = json.loads((RUST / "baseline.json").read_text())["commit"]
REPO = "https://github.com/taciclei/symfony/commit/"
MODES = ("php", "rust")
# These runners also time the branch without the extension.
THREE_WAY = ("component-calls", "api-calls")


class Suite(NamedTuple):
    component: str
    runner: str
    flags: tuple[str, ...] = ()
    iterations: int = 2500
    rounds: int = 11


SUITES = {
    "event-dispatcher": Suite("EventDispatcher", "event-dispatcher", (), 10000),
    "http-foundation": Suite("HttpFoundation", "http-foundation", ("--all",)),
    "routing": Suite("Routing", "event-dispatcher", ("--routing",)),
}
for component, prefix, groups in [
    ("HttpKernel", "kernel", ("events", "controllers", "arguments", "optional-arguments",
                              "exception-status", "resolver-chain", "named-arguments", "metadata")),
    ("Config", "config", ("resources", "keys", "values", "defaults", "arrays")),
]:
    for group in groups:
        name = f"{prefix}-{group}"
        SUITES[name] = Suite(component, "json-controller", ("--" + name,))
for name, option, iterations, rounds in (
    ("compile-finalization", "--container-compile-finalization", 4096, 31),
    ("tracked-definitions", "--container-tracked-definitions", 4096, 31),
    ("container-availability", "--container-availability", 150000, 15),
    ("container-service", "--container-service", 150000, 15),
    ("container-recovery", "--container-recovery", 35500, 15),
    ("container-locator", "--container-locator", 150000, 15),
    ("container-factory", "--container-factory", 11000, 15),
    ("container-runtime-locators", "--container-runtime-locators", 16384, 15),
    ("container-expression-factories", "--container-expression-factories", 2048, 15),
    ("container-locator-dumps", "--container-locator-dumps", 4096, 15),
):
    for preload in (False, True):
        flags = (option,) + (("--preload-compiler",) if preload else ())
        SUITES[name + ("-preload" if preload else "")] = Suite(
            "DependencyInjection", "json-controller", flags, iterations, rounds,
        )
for name, component in (("dispatcher", "EventDispatcher"), ("foundation", "HttpFoundation"),
                        ("container", "DependencyInjection")):
    SUITES[name + "-calls"] = Suite(component, "component-calls", ("--group", name), 10000)
for name, component in (("serializer", "Serializer"), ("validator", "Validator"),
                        ("property", "PropertyAccess"), ("yaml", "Yaml"),
                        ("json-path", "JsonPath"), ("json-streamer", "JsonStreamer"), ("mime", "Mime"), ("error", "ErrorHandler"), ("object-mapper", "ObjectMapper"), ("uid", "Uid"), ("http", "HttpFoundation")):
    SUITES[name + "-calls"] = Suite(component, "api-calls", ("--group", name), 10000)
SUITES["json-controller"] = Suite("JSON controller", "json-controller")
SUITES["bundle"] = Suite("FrameworkBundle", "bundle", (), 64)


def backends(spec):
    return (*MODES, "fallback") if spec.runner in THREE_WAY else MODES


def valid_series(values, rounds):
    return (isinstance(values, list) and len(values) == rounds
            and all(type(v) in (float, int) and math.isfinite(v) and v > 0 for v in values))


def validate(name, data):
    spec = SUITES[name]
    datetime.strptime(data["date"], "%Y-%m-%d")
    if (data["suite"] != name or data["reference"] != BASELINE
            or not re.fullmatch("[0-9a-f]{40}", data["revision"])
            or data["rounds"] != spec.rounds or data["iterations"] != spec.iterations
            or data["flags"] != list(spec.flags) or not data["environment"]):
        raise ValueError(f"Invalid measurement metadata for {name}")
    rows = data["samples_ns"]
    if not rows or len(rows) != data["cases"]:
        raise ValueError(f"Missing cases in {name}")
    for key, pair in rows.items():
        if (not key or set(pair) != set(backends(spec))
                or not all(valid_series(pair[mode], spec.rounds) for mode in backends(spec))):
            raise ValueError(f"Invalid samples for {name} / {key}")


def record(name, raw, revision, environment, date):
    spec = SUITES[name]
    if spec.runner == "bundle":
        if raw["revisions"] != {"php": BASELINE, "rust": revision} or raw["preload"]:
            raise ValueError("Unexpected FrameworkBundle revisions or preload mode")
        rows = raw["samples_ns"]
        expected = {phase + "_" + op for phase in ("cold", "warm", "fpm") for op in ("boot", "ten_requests")}
        if set(rows) != expected:
            raise ValueError("Missing FrameworkBundle phase")
    else:
        if raw["reference"] != BASELINE or raw.get("preload_compiler", False) != ("--preload-compiler" in spec.flags):
            raise ValueError(f"Unexpected PHP source or preload mode for {name}")
        samples = raw["samples"]
        if set(samples) != set(backends(spec)) or any(len(samples[m]) != spec.rounds for m in backends(spec)):
            raise ValueError(f"Missing rounds in {name}")
        keys = list(samples["php"][0])
        if any(list(row) != keys for mode in backends(spec) for row in samples[mode]):
            raise ValueError(f"Unpaired cases in {name}")
        rows = {k: {m: [row[k] for row in samples[m]] for m in backends(spec)} for k in keys}
    data = {
        "suite": name, "revision": revision, "reference": BASELINE, "date": date,
        "environment": environment, "flags": list(spec.flags), "iterations": raw["iterations"],
        "rounds": spec.rounds, "cases": len(rows), "samples_ns": rows,
    }
    validate(name, data)
    return data


def encode(data):
    # One line per operation keeps the measured samples visible in Git diffs.
    metadata = {k: v for k, v in data.items() if k != "samples_ns"}
    rows = [f"    {json.dumps(k)}: {json.dumps(values, allow_nan=False)}"
            for k, values in data["samples_ns"].items()]
    return json.dumps(metadata, indent=2)[:-2] + ',\n  "samples_ns": {\n' + ",\n".join(rows) + "\n  }\n}\n"


class Result(NamedTuple):
    name: str
    php: float
    rust: float
    saved: float
    wins: int


def summarize(key, pair):
    php, rust = (statistics.median(pair[m]) for m in MODES)
    wins = sum(r < p for p, r in zip(pair["php"], pair["rust"]))
    return Result(key, php, rust, 100 * (1 - rust / php), wins)


def revision_link(sha):
    return f"[`{sha[:10]}`]({REPO}{sha})"


def cell(text):
    return (text.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")
            .replace("|", r"\|").replace("\n", " "))


def render(records):
    if set(records) != set(SUITES):
        raise ValueError("The report requires every registered suite")
    components = defaultdict(list)
    details = []
    index = []
    for name, spec in SUITES.items():
        data = records[name]
        validate(name, data)
        rows = [summarize(k, v) for k, v in data["samples_ns"].items()]
        components[spec.component].extend(rows)
        revision = revision_link(data["revision"])
        index.append(f"| [{name}](#{name}) | {data['date']} | {revision} | "
                     f"{sum(r.saved > 0 for r in rows)}/{len(rows)} | "
                     f"{statistics.median(r.saved for r in rows):+.2f}% |")
        compare = spec.runner in THREE_WAY
        extra = " Branch PHP (ns) |" if compare else ""
        unit, scale = ("ms", 1_000_000) if name == "bundle" else ("ns", 1)
        details.extend([
            f"### {name}", "",
            f"{spec.component} · {data['date']} · {revision} · {cell(data['environment'])} · "
            f"{spec.rounds} rounds · {spec.iterations:,} iteration budget · [Samples](performance/{name}.json)", "",
            "<details>", f"<summary>All {len(rows)} cases, slowest relative results first</summary>", "",
            f"| Case | PHP ({unit}) |{extra} With Rust ({unit}) | Time saved | Faster pairs |",
            "| --- | ---: | ---: | ---: | ---: |" + (" ---: |" if compare else ""),
        ])
        for row in sorted(rows, key=lambda r: r.saved):
            fallback = f" {statistics.median(data['samples_ns'][row.name]['fallback']):,.3f} |" if compare else ""
            details.append(f"| {cell(row.name)} | {row.php / scale:,.3f} |{fallback} {row.rust / scale:,.3f} | "
                           f"{row.saved:+.2f}% | {row.wins}/{spec.rounds} |")
        details.extend(["", "</details>", ""])

    lines = [
        "# Symfony Rust performance", "",
        f"PHP baseline {revision_link(BASELINE)} from the 8.3 branch. "
        "Each row covers the measured workloads on the listed revisions. "
        "Positive percentages mean less elapsed time with the extension. Negative values mean more time.", "",
        "## By component", "",
        "| Component | Faster / measured | Slower | Median time saved | Worst | Best |",
        "| --- | ---: | ---: | ---: | ---: | ---: |",
    ]
    for component, rows in components.items():
        if component == "JSON controller":
            lines.extend([
                "", "## Application workloads", "",
                "The JSON controller spans several components. The FrameworkBundle workload includes "
                "Doctrine and Twig in PHP. It measures boot and ten requests separately in cold CLI, "
                "warm CLI and persistent PHP-FPM. The FPM run measures the application inside the worker.", "",
                "| Workload | Faster / measured | Slower | Median time saved | Worst | Best |",
                "| --- | ---: | ---: | ---: | ---: | ---: |",
            ])
        gains = [r.saved for r in rows]
        first = next(k for k, s in SUITES.items() if s.component == component)
        lines.append(f"| [{component}](#{first}) | {sum(g > 0 for g in gains)}/{len(rows)} | "
                     f"{sum(g < 0 for g in gains)} | {statistics.median(gains):+.2f}% | "
                     f"{min(gains):+.2f}% | {max(gains):+.2f}% |")
    lines.extend([
        "", "## How to read the results", "",
        "Each case uses the median time per operation for each backend across alternating rounds with OPcache. "
        "Time saved is `100 × (1 − Rust median / PHP median)`. Faster pairs count rounds in which the extension "
        "took less time. Ties count toward the total only. Small differences can reflect system noise.", "",
        "The public call benchmarks of [components](benchmarks/component-calls.php) and [JSON APIs](benchmarks/api-calls.php) also time the same branch without the extension "
        "in the Branch PHP column. The percentages still compare the extension with the pinned PHP source. "
        "In HttpFoundation, `sessionGet` reads Request::getSession() and `sessionAttributeGet` reads Session::get(). "
        "The Serializer cases include the messages of Messenger. "
        "Each private range iteration creates a request. Each streaming iteration sends 1,000 rows to an output buffer.", "",
        "The summary gives each case equal weight. It estimates neither application traffic nor total time saved. "
        "Controls and slower cases stay in the report. The iteration budget can be scaled by the workload. "
        "DependencyInjection covers compilation, resource tracking and public service queries with and without "
        "compiler preload. The availability suites call `has()` and `initialized()`. The service suites call `get()`. "
        "The locator suites exercise generated service maps. The factory suites read live closures, type maps and errors. "
        "Runtime locators measure construction by the builder. Expression factories resolve deferred arguments. "
        "Locator dumps cover fresh and cached maps and complete containers.", "",
        "## Refreshing the report", "",
        "From the repository root, build the release extension for the same PHP binary used by the "
        "[benchmark tools](tools/). Install the [test runtimes](README.md#build) first. "
        "Use the suite headings below to refresh only the affected measurements.", "",
        "```sh",
        "python3 rust/tools/report-performance.py --refresh compile-finalization compile-finalization-preload --extension \"$extension\"",
        "python3 rust/tools/report-performance.py --check",
        "```", "",
        "Use `--refresh all` for every suite and `--fpm` to specify a PHP-FPM binary. "
        "Commit the refreshed [sample files](performance/) and this report together. "
        "Git history retains the previous measurements. The check recomputes the tables offline.", "",
        "## Workload index", "",
        "| Suite | Measured (UTC) | Source | Faster / measured | Median time saved |",
        "| --- | --- | --- | ---: | ---: |", *index, "",
        "## Measurements", "",
    ])
    return "\n".join(lines + details)


def collect(name, args, revision, environment, target):
    spec = SUITES[name]
    command = [
        sys.executable, str(RUST / "tools" / f"benchmark-{spec.runner}.py"),
        "--php", args.php, "--extension", str(args.extension.resolve(strict=True)),
        "--rounds", str(spec.rounds), "--iterations", str(spec.iterations),
        "--json", str(target), *spec.flags,
    ]
    if spec.runner == "bundle":
        command.extend(["--fpm", args.fpm])
    else:
        command.append("--report-only")
    subprocess.run(command, cwd=ROOT, check=True)
    return record(name, json.loads(target.read_text()), revision, environment,
                  datetime.now(timezone.utc).date().isoformat())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--refresh", nargs="+", choices=(*SUITES, "all"))
    mode.add_argument("--check", action="store_true")
    parser.add_argument("--php", default="php")
    parser.add_argument("--fpm", default="php-fpm")
    parser.add_argument("--extension", type=Path)
    args = parser.parse_args()
    records = {p.stem: json.loads(p.read_text()) for p in DATA.glob("*.json")}
    if args.check:
        if render(records) != REPORT.read_text():
            raise ValueError("The performance report is out of date")
        print(f"Verified {len(records)} suites and {sum(r['cases'] for r in records.values())} timings.")
        return
    if not args.extension:
        parser.error("--refresh requires the matching --extension")
    revision = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    if subprocess.run(["git", "diff", "--quiet", "HEAD", "--", "src", "rust/src", "rust/benchmarks",
                       "rust/build.rs", "rust/Cargo.toml", "rust/Cargo.lock"], cwd=ROOT).returncode:
        raise ValueError("Commit the measured source before recording timings against HEAD")
    environment = subprocess.check_output([
        args.php, "-r", 'echo "PHP ", PHP_VERSION, " ", PHP_OS_FAMILY, " ", php_uname("m"), PHP_ZTS ? " ZTS" : " NTS";',
    ], text=True)
    selected = SUITES if "all" in args.refresh else dict.fromkeys(args.refresh)
    with tempfile.TemporaryDirectory(prefix="sf-performance-") as tmp:
        for name in selected:
            records[name] = collect(name, args, revision, environment, Path(tmp) / f"{name}.json")
    report = render(records)
    DATA.mkdir(exist_ok=True)
    for name in selected:
        (DATA / f"{name}.json").write_text(encode(records[name]))
    REPORT.write_text(report)


if __name__ == "__main__":
    main()
