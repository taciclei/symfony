#!/usr/bin/env python3
"""Measure FrankenPHP and the Rust server with the same PHP. Needs wrk."""

import argparse
import json
from pathlib import Path
import re
import signal
import statistics
import subprocess
import tempfile
import threading
import time

import check

ORDER = json.dumps({"email": "ada@example.com", "lines": [{"sku": "A-1", "quantity": 2}, {"sku": "B-2", "quantity": 1}]})
CASES = {
    "20 products": ("GET", "/products?page=3", None, 200),
    "1 product": ("GET", "/products/12", None, 200),
    "order": ("POST", "/orders", ORDER, 201),
}


def server(args, directory, name, port, extension):
    command = [args.server, "--listen", f"127.0.0.1:{port}", "--workers", str(args.threads), "--php", args.php]
    for value in ["opcache.enable=1", "memory_limit=512M", *([f"extension={extension}"] if extension else [])]:
        command += ["--php-arg", "-d", "--php-arg", value]
    log = open(Path(directory, name + ".log"), "w")
    process = subprocess.Popen([*command, str(check.ROOT / "worker.php")], stdout=log, stderr=subprocess.STDOUT)
    process.log = Path(log.name)
    return process


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("extension")
    parser.add_argument("server")
    parser.add_argument("--php", default="php")
    parser.add_argument("--frankenphp", default="frankenphp")
    parser.add_argument("--threads", type=int, default=2)
    parser.add_argument("--clients", type=int, default=8)
    parser.add_argument("--rounds", type=int, default=9)
    args = parser.parse_args()
    extension = str(Path(args.extension).resolve())
    with tempfile.TemporaryDirectory() as directory:
        servers = {
            "FrankenPHP": (18311, check.start(args, directory, "fp", 18311, None)),
            "FrankenPHP + extension": (18312, check.start(args, directory, "fr", 18312, extension)),
            "Rust server": (18313, server(args, directory, "sp", 18313, None)),
            "Rust server + extension": (18314, server(args, directory, "sr", 18314, extension)),
        }
        try:
            reference = {}
            for name, (port, process) in servers.items():
                for attempt in range(150):
                    try:
                        check.send(threading.local(), port, ("GET", "/products/1", None))
                        break
                    except OSError:
                        time.sleep(0.2)
                else:
                    raise SystemExit(f"{name} did not start:\n{process.log.read_text()[-4000:]}")
                for case, (*call, status) in CASES.items():
                    for _ in range(200):
                        result = check.send(threading.local(), port, call)[:3]
                    if result[0] != status or result != reference.setdefault(case, result):
                        raise SystemExit(f"{name}, {case}: {result}\n{reference.get(case)}")
            script = Path(directory, "order.lua")
            script.write_text(f"wrk.method = 'POST'\nwrk.headers['Content-Type'] = 'application/json'\nwrk.body = [[{ORDER}]]\n")
            speeds = {}
            names = list(servers)
            for turn in range(args.rounds):
                for case, (method, path, _, _) in CASES.items():
                    for name in names[turn % len(names):] + names[:turn % len(names)]:
                        command = ["wrk", "-t1", f"-c{args.clients}", "-d2s", "-H", "Host: localhost"]
                        if method == "POST":
                            command += ["-s", str(script)]
                        output = subprocess.run([*command, f"http://127.0.0.1:{servers[name][0]}{path}"],
                                                check=True, capture_output=True, text=True).stdout
                        if "Non-2xx" in output or "Socket errors" in output:
                            raise SystemExit(f"{name}, {case}:\n{output}")
                        speeds.setdefault((case, name), []).append(float(re.search(r"Requests/sec:\s+([\d.]+)", output)[1]))
            for case in CASES:
                first = statistics.median(speeds[case, names[0]])
                for name in names:
                    values = speeds[case, name]
                    median = statistics.median(values)
                    print(f"{case:12} {name:26} {median:8.0f} requests/s  x{median / first:.2f}  [{min(values):.0f}-{max(values):.0f}]")
        finally:
            for _, process in servers.values():
                process.send_signal(signal.SIGTERM)
            for _, process in servers.values():
                try:
                    process.wait(20)
                except subprocess.TimeoutExpired:
                    process.kill()


if __name__ == "__main__":
    main()
