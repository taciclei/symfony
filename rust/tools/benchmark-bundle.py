#!/usr/bin/env python3
"""Compare a standalone FrameworkBundle installation with pinned PHP."""

import argparse
import contextlib
import json
import math
import os
from pathlib import Path
import pwd
import runpy
import shutil
import signal
import statistics
import subprocess
import tempfile
import time


ROOT = Path(__file__).resolve().parents[2]
TOOLS = ROOT / "rust/tools"
BENCH = ROOT / "rust/benchmarks/bundle-cycle.php"
MODES = ("php", "rust")


def install(directory, revision, mode, args):
    export = runpy.run_path(str(TOOLS / "export-native.py"))
    bundle = runpy.run_path(str(TOOLS / "test-bundle-install.py"))
    source = directory / "source"
    archive = directory / "source.tar"
    directory.mkdir()
    export["unpack"](revision, ["composer.json", "LICENSE", "README.md", "src"], source, archive)
    components = export["components"](source, revision, archive)
    app = directory / "app"
    shutil.copytree(ROOT / "rust/bundle-runtime", app, ignore=shutil.ignore_patterns("var", "vendor"))
    shutil.copyfile(BENCH, app / "bench.php")
    command = [args.php]
    if mode == "php":
        bundle["prepare_reference"](app, components, command, args.composer)
    else:
        command += ["-d", f"extension={args.extension}"]
    bundle["run"](app, [*command, args.composer, "install", "--prefer-dist", "--classmap-authoritative", *bundle["FLAGS"]])
    archive.unlink()
    shutil.rmtree(source)
    shutil.rmtree(components)
    return app


def cli(app, mode, phase, args):
    command = [args.php, "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if mode == "rust":
        command += ["-d", f"extension={args.extension}"]
    if args.preload:
        command += ["-d", f"opcache.preload={app / 'preload-http.php'}"]
    command += ["bench.php", mode, phase, "preload" if args.preload else "normal", str(args.iterations)]
    run = subprocess.run(command, cwd=app, capture_output=True, text=True, timeout=120)
    if run.returncode or run.stderr:
        raise RuntimeError(f"Failed {mode} {phase} boot\n{run.stderr}{run.stdout}")
    return json.loads(run.stdout)


@contextlib.contextmanager
def worker(app, mode, args):
    with tempfile.TemporaryDirectory(prefix="sf-bundle-", dir="/tmp") as tmp:
        address = Path(tmp) / "worker.sock"
        config = Path(tmp) / "fpm.conf"
        config.write_text(f"""[global]
error_log = {tmp}/error.log
daemonize = no
[benchmark]
user = {pwd.getpwuid(os.getuid()).pw_name}
listen = {address}
listen.mode = 0600
pm = static
pm.max_children = 1
pm.max_requests = 0
catch_workers_output = yes
clear_env = yes
security.limit_extensions = .php
""")
        command = [args.fpm, "-y", str(config), "-F", "-O", "-d", "opcache.enable=1", "-d", "opcache.file_update_protection=0"]
        if os.geteuid() == 0:
            command += ["-R", "-d", "opcache.preload_user=root"]
        if mode == "rust":
            command += ["-d", f"extension={args.extension}"]
        if args.preload:
            command += ["-d", f"opcache.preload={app / 'var/cache/prod/App_KernelProdContainer.preload.php'}"]
        with (Path(tmp) / "process.log").open("w+") as log:
            process = subprocess.Popen(command, cwd=app, stdout=log, stderr=subprocess.STDOUT)
            try:
                deadline = time.monotonic() + 30
                while not address.exists():
                    if process.poll() is not None or time.monotonic() > deadline:
                        log.seek(0)
                        raise RuntimeError("PHP-FPM startup failed\n" + log.read())
                    time.sleep(0.05)
                yield address
            finally:
                if process.poll() is None:
                    process.send_signal(signal.SIGQUIT)
                    process.wait(timeout=20)


def sample_fpm(request, address, app, mode, args):
    status, result, errors = request(address, {
        "SCRIPT_FILENAME": app / "bench.php", "SCRIPT_NAME": "/bench.php", "REQUEST_METHOD": "GET",
        "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "localhost", "SERVER_PORT": "80",
        "HTTP_HOST": "localhost", "REQUEST_URI": "/bench.php", "REMOTE_ADDR": "127.0.0.1",
        "BENCH_BACKEND": mode, "BENCH_PRELOAD": "preload" if args.preload else "normal",
        "BENCH_ITERATIONS": str(args.iterations),
    })
    if status != 200 or errors:
        raise RuntimeError(f"Unexpected PHP-FPM response from {mode}: {status}, {errors}")
    return result


def measure(apps, args):
    cache_state = runpy.run_path(str(TOOLS / "test-bundle-install.py"))["cache_state"]
    samples = {}
    digests = {}
    pids = {}

    def record(mode, phase, result, warmup=False):
        pid, boot, cycle, digest = result
        if not all(math.isfinite(v) and v > 0 for v in (boot, cycle)):
            raise RuntimeError("Invalid sample duration.")
        workload = "first" if phase == "cold" else "repeated"
        if digests.setdefault(workload, digest) != digest:
            raise RuntimeError(f"Different {workload} responses in {mode} ({phase}).")
        if phase == "fpm" and pids.setdefault(mode, pid) != pid:
            raise RuntimeError(f"The {mode} worker restarted.")
        if not warmup:
            for name, value in (("boot", boot), ("ten_requests", cycle)):
                samples.setdefault(f"{phase}_{name}", {m: [] for m in MODES})[mode].append(value)

    for index in range(args.rounds):
        for mode in reversed(MODES) if index % 2 else MODES:
            app = apps[mode]
            if (app / "var").exists():
                shutil.rmtree(app / "var")
            record(mode, "cold", cli(app, mode, "cold", args))
            state = cache_state(app)
            record(mode, "warm", cli(app, mode, "warm", args))
            if state != cache_state(app):
                raise RuntimeError(f"Rebuilt container in warm {mode} CLI.")
    if args.fpm:
        request = runpy.run_path(str(TOOLS / "test-event-dispatcher-lifecycle.py"))["request"]
        with contextlib.ExitStack() as stack:
            sockets = {m: stack.enter_context(worker(apps[m], m, args)) for m in MODES}
            states = {m: cache_state(apps[m]) for m in MODES}
            for index in range(-3, args.rounds):
                for mode in reversed(MODES) if index % 2 else MODES:
                    record(mode, "fpm", sample_fpm(request, sockets[mode], apps[mode], mode, args), index < 0)
            if any(states[m] != cache_state(apps[m]) for m in MODES):
                raise RuntimeError("The persistent worker rebuilt the container.")
    return {"samples_ns": samples, "digests": digests, "workers": pids}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--composer", default="composer")
    parser.add_argument("--fpm", help="Also measure persistent workers with this PHP-FPM executable")
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--preload", action="store_true")
    parser.add_argument("--iterations", type=int, default=64)
    parser.add_argument("--rounds", type=int, default=31)
    parser.add_argument("--json", type=Path)
    args = parser.parse_args()
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")
    composer = shutil.which(args.composer)
    if not composer:
        parser.error("Composer is required.")
    args.composer = Path(composer).resolve()
    args.extension = args.extension.resolve(strict=True)
    if args.fpm:
        args.fpm = shutil.which(args.fpm)
        if not args.fpm:
            parser.error("Could not find PHP-FPM.")
        args.fpm = str(Path(args.fpm).resolve())
    revisions = {
        "php": json.loads((ROOT / "rust/baseline.json").read_text())["commit"],
        "rust": subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip(),
    }
    if not (php := shutil.which(args.php)):
        parser.error("Could not find PHP.")
    args.php = str(Path(php).resolve())
    with tempfile.TemporaryDirectory(prefix="sf-bundle-perf-") as tmp:
        apps = {m: install(Path(tmp).resolve() / m, revisions[m], m, args) for m in MODES}
        result = measure(apps, args)
    result.update(revisions=revisions, iterations=args.iterations, preload=args.preload)
    if args.json:
        args.json.write_text(json.dumps(result, indent=2) + "\n")
    for name, row in result["samples_ns"].items():
        php, rust = [statistics.median(row[m]) / 1e6 for m in MODES]
        wins = sum(r < p for p, r in zip(row["php"], row["rust"]))
        print(f"{name}: PHP {php:.3f} ms, Rust {rust:.3f} ms, Rust/PHP {rust/php:.3f}, lower native time in {wins}/{args.rounds} rounds")


if __name__ == "__main__":
    main()
