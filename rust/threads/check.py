#!/usr/bin/env python3
"""Compare the extension with PHP in FrankenPHP, with many threads at once."""

import argparse
import concurrent.futures
import http.client
import json
import os
from pathlib import Path
import random
import signal
import subprocess
import tempfile
import threading
import time

ROOT = Path(__file__).resolve().parent
CONFIG = """{
    admin off
    auto_https off
    persist_config off
    frankenphp {
        num_threads %(all)d
        php_ini memory_limit 512M
        worker {
            file %(root)s/index.php
            num %(threads)d
        }
    }
}
http://:%(port)d {
    bind 127.0.0.1
    root %(root)s
    php_server {
        try_files index.php
    }
}
"""


def start(args, directory, name, port, extension, loop=-1):
    config = Path(directory, name)
    config.write_text(CONFIG % {
        "all": args.threads + 1, "threads": args.threads, "root": ROOT, "port": port,
    })
    env = dict(os.environ, FRANKENPHP_LOOP_MAX=str(loop), XDG_DATA_HOME=directory, XDG_CONFIG_HOME=directory)
    if extension:
        # The php_ini directive applies after PHP has loaded its extensions.
        scan = Path(directory, "ini")
        scan.mkdir(exist_ok=True)
        (scan / "symfony_rust.ini").write_text(f"extension={extension}\n")
        env["PHP_INI_SCAN_DIR"] = f":{scan}"
    log = open(Path(directory, name + ".log"), "w")
    process = subprocess.Popen([args.frankenphp, "run", "--config", str(config), "--adapter", "caddyfile"],
                               env=env, stdout=log, stderr=subprocess.STDOUT)
    process.log = Path(log.name)
    return process


def send(local, port, call):
    method, path, body = call
    for attempt in (0, 1):
        connection = getattr(local, "connection", None)
        if connection is None:
            connection = local.connection = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
        try:
            connection.request(method, path, body, {"Host": "localhost", **({"Content-Type": "application/json"} if body else {})})
            response = connection.getresponse()
            content = response.read()
            return response.status, response.getheader("Location"), content, response.getheader("X-Extension")
        except (http.client.HTTPException, OSError):
            local.connection = None
            if attempt:
                raise


def calls(count, seed):
    rand = random.Random(seed)
    for _ in range(count):
        kind = rand.randrange(4)
        if kind == 0:
            yield "GET", f"/products?page={rand.randrange(500)}", None
        elif kind == 1:
            yield "GET", f"/products/{rand.randrange(5000)}", None
        elif kind == 2:
            yield "GET", f"/missing/{rand.randrange(50)}", None
        else:
            valid = rand.randrange(3)
            lines = [{"sku": rand.choice(["A-1", "", "B" * 30][: 1 if valid else 3]), "quantity": rand.randrange(1 if valid else -1, 9)}
                     for _ in range(rand.randrange(1 if valid else 0, 4))]
            order = {"email": "ada@example.com" if valid else rand.choice(["ada@example.com", "no"]), "lines": lines}
            yield "POST", "/orders", json.dumps(order)


def run(port, work, clients):
    local = threading.local()
    with concurrent.futures.ThreadPoolExecutor(clients) as pool:
        return list(pool.map(lambda call: send(local, port, call), work))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("extension", nargs="?")
    parser.add_argument("--frankenphp", default="frankenphp")
    parser.add_argument("--threads", type=int, default=8)
    parser.add_argument("--clients", type=int, default=32)
    parser.add_argument("--requests", type=int, default=20000)
    parser.add_argument("--rounds", type=int, default=5)
    parser.add_argument("--loop", type=int, default=500, help="Restart the script of a thread after this many requests.")
    args = parser.parse_args()
    extension = str(Path(args.extension).resolve()) if args.extension else None
    with tempfile.TemporaryDirectory() as directory:
        servers = {
            "PHP": (18301, start(args, directory, "php", 18301, None, args.loop)),
            "extension": (18302, start(args, directory, "rust", 18302, extension, args.loop)),
        }
        try:
            for name, (port, process) in servers.items():
                for _ in range(100):
                    try:
                        status, _, _, loaded = send(threading.local(), port, ("GET", "/products/1", None))
                        break
                    except OSError:
                        time.sleep(0.2)
                else:
                    raise SystemExit(f"{name} did not start:\n{process.log.read_text()[-4000:]}")
                expected = "1" if extension and name == "extension" else "0"
                if (status, loaded) != (200, expected):
                    raise SystemExit(f"{name}: status {status}, extension {loaded}\n{process.log.read_text()[-4000:]}")
            statuses = {}
            for seed in range(args.rounds):
                work = list(calls(args.requests, seed))
                results = {}
                for name, (port, process) in list(servers.items())[::-1 if seed % 2 else 1]:
                    results[name] = [result[:3] for result in run(port, work, args.clients)]
                    if process.poll() is not None:
                        raise SystemExit(f"{name} stopped:\n{process.log.read_text()[-4000:]}")
                for call, left, right in zip(work, results["PHP"], results["extension"]):
                    if left != right:
                        raise SystemExit(f"Different responses to {call}:\n{left}\n{right}")
                    statuses[left[0]] = statuses.get(left[0], 0) + 1
            print(f"MATCH: {sum(statuses.values())} concurrent requests, statuses {dict(sorted(statuses.items()))}.")
        finally:
            for _, process in servers.values():
                process.send_signal(signal.SIGTERM)
            for name, (_, process) in servers.items():
                try:
                    code = process.wait(20)
                except subprocess.TimeoutExpired:
                    process.kill()
                    code = "killed"
                if code != 0:
                    print(f"{name} ended with {code}:\n{process.log.read_text()[-3000:]}")
                    raise SystemExit(1)


if __name__ == "__main__":
    main()
