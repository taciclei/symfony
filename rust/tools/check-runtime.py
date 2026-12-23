#!/usr/bin/env python3
"""Verify late session writes and OPcache disk reuse across extension changes."""

import argparse
from pathlib import Path
import runpy
import subprocess
import tempfile


TOOLS = Path(__file__).resolve().parent
ROOT = TOOLS.parents[1]
PROBES = ROOT / "rust/integration"


def check_abi(args):
    for mode, extension in (("php", None), ("rust", args.extension), ("legacy", args.previous_extension)):
        if mode == "legacy" and not extension:
            continue
        command = [args.php, "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
        if extension:
            command += ["-d", f"extension={extension}"]
        if mode == "legacy":
            command += ["-d", "disable_functions=symfony_rust_compiler_passes,symfony_rust_request_etags"]
        result = subprocess.run([*command, str(PROBES / "extension-abi.php"), mode], check=True,
                                capture_output=True, text=True, timeout=30)
        if result.stdout != mode or result.stderr:
            raise RuntimeError(f"Unexpected {mode} ABI result: {result}")
        print(f"Container compilation and request header parsing succeeded with {mode}.")


def file_cache(args, directory):
    command = [args.php, "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0",
               "-d", "opcache.file_cache_only=1", "-d", f"opcache.file_cache={directory}"]
    roots = {}
    for mode in ("rust", "rust", "php", "php", "rust"):
        options = ["-d", f"extension={args.extension}"] if mode == "rust" else []
        result = subprocess.run([*command, *options, str(PROBES / "extension-file-cache.php")],
                                check=True, capture_output=True, text=True, timeout=30)
        if result.stdout != mode or result.stderr:
            raise RuntimeError(f"Unexpected backend or diagnostics for {mode}: {result}")
        stored = {p.relative_to(directory).parts[0] for p in directory.rglob("Request.php.bin")}
        if mode not in roots:
            created = stored - set(roots.values())
            if len(created) != 1:
                raise RuntimeError(f"Expected a distinct cache directory for {mode}, found {stored}")
            roots[mode] = created.pop()
        if stored != set(roots.values()):
            raise RuntimeError(f"Unstable OPcache system ID for {mode}")
    print("PHP and Rust reused separate file caches across five processes.")


def shutdown(args, directory):
    worker = runpy.run_path(str(TOOLS / "benchmark-bundle.py"))["worker"]
    request = runpy.run_path(str(TOOLS / "test-event-dispatcher-lifecycle.py"))["request"]
    for mode in ("php", "rust"):
        marker = directory / (mode + ".log")
        with worker(ROOT, mode, args) as address:
            pid = None
            for index in range(9):
                status, result, errors = request(address, {
                    "SCRIPT_FILENAME": PROBES / "late-session-write.php", "SCRIPT_NAME": "/late-session-write.php",
                    "REQUEST_METHOD": "GET", "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "localhost",
                    "SERVER_PORT": "80", "LATE_WRITE": marker if index < 8 else "finish",
                })
                if pid is None:
                    pid = result[0]
                if status != 200 or errors or result != [pid, mode == "rust"]:
                    raise RuntimeError(f"Unexpected {mode} worker at request {index}: {status}, {result}, {errors}")
            if marker.read_text().splitlines() != [str(pid)] * 8:
                raise RuntimeError(f"Missing late writes for {mode}")
        print(f"{mode} completed eight late writes and a final request in the same PHP-FPM worker.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--fpm", required=True)
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--previous-extension", type=Path, help="Optional pre-ABI build for the same PHP binary")
    args = parser.parse_args()
    args.extension = args.extension.resolve(strict=True)
    args.preload = False
    check_abi(args)
    with tempfile.TemporaryDirectory(prefix="sf-runtime-", dir="/tmp") as tmp:
        file_cache(args, Path(tmp))
        shutdown(args, Path(tmp))
