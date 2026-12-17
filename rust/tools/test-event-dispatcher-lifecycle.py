#!/usr/bin/env python3

import argparse
import hashlib
import json
import os
from pathlib import Path
import pwd
import signal
import socket
import struct
import subprocess
import sys
import tempfile
import time

import request_body
import request_methods
import request_negotiation
import request_network
import request_path
import request_state
import response_core
import response_cache
import response_transport
import response_specialized
import streamed_responses
import sse_responses
import binary_responses
import cookies
import header_utils
import accept_items
import accept_headers
import files
import uploads
import ips
import request_stacks
import request_stack_pop
import attribute_bags
import flash_bags
import session_proxies
import sessions
import metadata_bags
import session_cookies
import native_sessions
import storage_bags
import storage_config
import storage_config_references
import storage_proxies
import storage_family
import core_session_handlers
import handler_factory
import redis_handlers
import memcached_handlers
import pdo_connections
import pdo_transactions
import pdo_schemas
import pdo_locks
import pdo_statements
import pdo_io
import pdo_mutations
import mongodb_handlers
import request_matchers
import matcher_lists
import matcher_patterns
import uri_signer
import url_guard
import url_helper


def record(kind, data=b""):
    return struct.pack("!BBHHBB", 1, kind, 1, len(data), 0, 0) + data


def length(value):
    return bytes([value]) if value < 128 else struct.pack("!I", value | 0x80000000)


def exact(stream, size):
    data = b""
    while len(data) < size:
        chunk = stream.recv(size - len(data))
        if not chunk:
            raise RuntimeError("The FPM worker closed an incomplete FastCGI response.")
        data += chunk
    return data


def exchange(address, parameters, body=b"", observe=None):
    pairs = b""
    for name, value in parameters.items():
        name, value = name.encode(), str(value).encode()
        pairs += length(len(name)) + length(len(value)) + name + value
    output, errors = b"", b""
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as stream:
        stream.settimeout(30)
        stream.connect(str(address))
        stream.sendall(record(1, struct.pack("!HB5x", 1, 0)) + record(4, pairs) + record(4))
        for offset in range(0, len(body), 65535):
            stream.sendall(record(5, body[offset:offset + 65535]))
        stream.sendall(record(5))
        while True:
            version, kind, identity, size, padding, _ = struct.unpack("!BBHHBB", exact(stream, 8))
            if version != 1 or identity != 1:
                raise RuntimeError("Unexpected FastCGI record.")
            data = exact(stream, size)
            exact(stream, padding)
            if kind == 6:
                output += data
                if observe is not None:
                    observe(data)
            elif kind == 7:
                errors += data
            elif kind == 3:
                application, protocol = struct.unpack("!IB3x", data)
                if application or protocol:
                    raise RuntimeError("The FastCGI request did not complete successfully.")
                break
    headers, separator, body = output.partition(b"\r\n\r\n")
    if not separator:
        raise RuntimeError("Missing FPM response headers: " + output.decode(errors="replace"))
    status = 200
    for header in headers.split(b"\r\n"):
        if header.lower().startswith(b"status:"):
            status = int(header.split()[1])
    return status, headers.split(b"\r\n"), body, errors.decode(errors="replace")


def request(address, parameters, body=b""):
    status, headers, body, errors = exchange(address, parameters, body)
    try:
        result = json.loads(body)
    except ValueError as error:
        raise RuntimeError(f"Invalid FPM JSON response: status={status}, stderr={errors!r}, body={body!r}") from error
    return status, result, errors


def check_result(result, mode, native, authoritative):
    expected = {"mode": mode, "native": native, "authoritative": authoritative, "shutdown": True, "opcache": True}
    if mode in ("compiled", "debug"):
        expected.update(iterations=30, nested=True, exception=True, early_response=True, collected=True)
    else:
        expected["fatal"] = mode == "fatal"
    for name, value in expected.items():
        if type(result.get(name)) is not type(value) or result.get(name) != value:
            raise RuntimeError(f"Unexpected {mode} result for {name}: {result!r}")


def cache_snapshot(directory):
    files = sorted(path for path in Path(directory).rglob("*") if path.is_file())
    if not files:
        raise RuntimeError("The kernel did not write a container cache.")
    return [(str(path.relative_to(directory)), path.stat().st_mtime_ns, hashlib.sha256(path.read_bytes()).hexdigest()) for path in files]


def cli(root, php, extension, authoritative):
    for native in (False, True):
        command = [php, "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
        if native:
            command += ["-d", "extension=" + str(extension)]
        with tempfile.TemporaryDirectory(prefix="sf-life-") as directory:
            for mode in ("compiled", "debug"):
                previous = None
                for temperature in ("cold", "warm"):
                    result = subprocess.run(command + [str(root / "rust/integration/probe.php"), mode, directory, str(int(native)), str(int(authoritative))], cwd=root, check=True, capture_output=True, text=True, timeout=60)
                    if result.stderr:
                        raise RuntimeError(result.stderr)
                    check_result(json.loads(result.stdout), mode, native, authoritative)
                    current = cache_snapshot(Path(directory) / mode / "cache")
                    if previous is not None and current != previous:
                        raise RuntimeError("The warm CLI request rewrote the container cache.")
                    previous = current
                    print(f"CLI {'rust' if native else 'php'} {mode} {temperature}: passed", flush=True)


def fpm(root, executable, extension, authoritative, memcached_extension=None, memcached_server="memcached", mongodb_extension=None, mongodb_server=None, php="php"):
    for native in (False, True):
        with tempfile.TemporaryDirectory(prefix="sf-fpm-", dir="/tmp") as directory:
            directory = Path(directory)
            address = directory / "worker.sock"
            config = directory / "fpm.conf"
            account = pwd.getpwuid(os.getuid()).pw_name
            config.write_text(f"""[global]
error_log = {directory}/error.log
pid = {directory}/master.pid
daemonize = no
[validation]
user = {account}
listen = {address}
listen.mode = 0600
pm = static
pm.max_children = 1
pm.max_requests = 0
catch_workers_output = yes
clear_env = yes
security.limit_extensions = .php
""")
            command = [executable, "-y", str(config), "-F", "-O", "-d", "opcache.enable=1", "-d", "opcache.file_update_protection=0", "-d", "display_errors=0", "-d", "log_errors=1"]
            if os.geteuid() == 0:
                command.append("-R")
            if memcached_extension:
                command += ["-d", "extension=" + str(memcached_extension)]
            if mongodb_extension:
                command += ["-d", "extension=" + str(mongodb_extension)]
            if native:
                command += ["-d", "extension=" + str(extension)]
            with (directory / "process.log").open("w+") as log:
                process = subprocess.Popen(command, cwd=root, stdout=log, stderr=subprocess.STDOUT)
                try:
                    deadline = time.monotonic() + 15
                    while not address.exists():
                        if process.poll() is not None or time.monotonic() > deadline:
                            log.seek(0)
                            raise RuntimeError("FPM startup failed: " + log.read())
                        time.sleep(0.05)
                    worker, samples, caches = None, [], {}
                    modes = ["compiled", "debug"] * 5 + ["fatal", "compiled", "exit", "debug"] * 5
                    for index, mode in enumerate(modes):
                        status, result, errors = request(address, {
                            "SCRIPT_FILENAME": root / "rust/integration/probe.php",
                            "SCRIPT_NAME": "/probe.php", "REQUEST_METHOD": "GET", "QUERY_STRING": "mode=" + mode,
                            "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "localhost", "SERVER_PORT": "80",
                            "SYMFONY_LIFECYCLE_DIR": directory / "application",
                            "SYMFONY_EXPECT_NATIVE": int(native), "SYMFONY_AUTHORITATIVE": int(authoritative),
                        })
                        check_result(result, mode, native, authoritative)
                        if mode in ("compiled", "debug"):
                            current = cache_snapshot(directory / "application" / mode / "cache")
                            if mode in caches and current != caches[mode]:
                                raise RuntimeError("A warm FPM request rewrote the container cache.")
                            caches[mode] = current
                        if status != (500 if mode == "fatal" else 200):
                            raise RuntimeError(f"Unexpected HTTP status {status} for {mode}.")
                        if errors and (mode != "fatal" or "Expected lifecycle probe failure." not in errors):
                            raise RuntimeError(errors)
                        if worker is not None and result["pid"] != worker:
                            raise RuntimeError("FPM replaced the worker between requests.")
                        worker = result["pid"]
                        if index >= 10:
                            rss = subprocess.check_output(["ps", "-o", "rss=", "-p", str(worker)], text=True)
                            samples.append(int(rss.strip()))
                    if max(samples) - min(samples) > 32 * 1024:
                        raise RuntimeError("FPM RSS grew beyond the 32 MiB lifecycle smoke-test budget.")
                    print(f"FPM {'rust' if native else 'php'}: {len(modes)} requests in one worker; cold/warm, exception, exit and recovery passed", flush=True)
                    request_body.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker)
                    request_methods.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker)
                    request_network.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker)
                    request_path.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker)
                    request_negotiation.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker)
                    request_state.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker, directory)
                    response_core.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker)
                    response_cache.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker)
                    response_transport.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    response_specialized.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    streamed_responses.run(lambda parameters, body, observe: exchange(address, parameters, body, observe), root, native, authoritative, worker, directory)
                    sse_responses.run(lambda parameters, body, observe: exchange(address, parameters, body, observe), root, native, authoritative, worker, directory)
                    binary_responses.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    cookies.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    header_utils.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    accept_items.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    accept_headers.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    files.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    uploads.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    ips.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    request_stacks.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    request_stack_pop.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker)
                    attribute_bags.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker, directory)
                    flash_bags.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker, directory)
                    session_proxies.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker, directory)
                    sessions.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker, directory)
                    metadata_bags.run(lambda parameters, body: request(address, parameters, body), root, native, authoritative, worker, directory)
                    session_cookies.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    native_sessions.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    storage_bags.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    storage_proxies.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    storage_family.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    core_session_handlers.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    handler_factory.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    redis_handlers.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    memcached_handlers.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory, memcached_server)
                    pdo_connections.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    pdo_transactions.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    pdo_schemas.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    pdo_locks.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    pdo_statements.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    pdo_io.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    pdo_mutations.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                    mongodb_handlers.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory, php, mongodb_server, mongodb_extension)
                    request_matchers.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker)
                    matcher_lists.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker)
                    matcher_patterns.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker)
                    uri_signer.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker)
                    url_guard.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker)
                    url_helper.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker)
                    storage_config.run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, worker, directory)
                finally:
                    if process.poll() is None:
                        process.send_signal(signal.SIGQUIT)
                        try:
                            process.wait(timeout=10)
                        except subprocess.TimeoutExpired:
                            process.kill()
                            process.wait(timeout=5)
                    if process.returncode != 0:
                        log.seek(0)
                        raise RuntimeError("FPM did not shut down cleanly: " + log.read())

        response_transport.without_finish(exchange, root, executable, extension, native, authoritative)


def main():
    parser = argparse.ArgumentParser(description="Compare EventDispatcher lifecycle behavior in CLI and a private PHP-FPM pool.")
    parser.add_argument("--php", default="php")
    parser.add_argument("--locale-php", help="PHP CLI without statically compiled intl for the isolated Locale checks")
    parser.add_argument("--php-fpm", required=True)
    parser.add_argument("--extension", required=True, type=Path)
    parser.add_argument("--memcached-extension", type=Path)
    parser.add_argument("--memcached-server", default="memcached")
    parser.add_argument("--mongodb-extension", type=Path)
    parser.add_argument("--mongodb-server")
    parser.add_argument("--authoritative", action="store_true")
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[2]
    extension = args.extension.resolve(strict=True)
    guard = [sys.executable, "rust/tools/check-tests.py"]
    subprocess.run(guard, cwd=root, check=True)
    request_state.locale(root, args.locale_php or args.php, extension)
    response_transport.cli(root, args.php, extension)
    streamed_responses.cli(root, args.php, extension)
    sse_responses.cli(root, args.php, extension)
    binary_responses.cli(root, args.php, extension)
    cookies.cli(root, args.php, extension)
    header_utils.cli(root, args.php, extension)
    accept_items.cli(root, args.php, extension)
    accept_headers.cli(root, args.php, extension)
    files.cli(root, args.php, extension)
    uploads.cli(root, args.php, extension)
    ips.cli(root, args.php, extension)
    request_stacks.cli(root, args.php, extension)
    request_stack_pop.cli(root, args.php, extension)
    attribute_bags.cli(root, args.php, extension)
    flash_bags.cli(root, args.php, extension)
    session_proxies.cli(root, args.php, extension)
    sessions.cli(root, args.php, extension)
    metadata_bags.cli(root, args.php, extension)
    session_cookies.cli(root, args.php, extension)
    native_sessions.cli(root, args.php, extension)
    storage_bags.cli(root, args.php, extension)
    storage_config.cli(root, args.php, extension)
    storage_config_references.cli(root, args.php, extension)
    storage_proxies.cli(root, args.php, extension)
    storage_family.cli(root, args.php, extension)
    core_session_handlers.cli(root, args.php, extension)
    handler_factory.cli(root, args.php, extension)
    redis_handlers.cli(root, args.php, extension)
    memcached_handlers.cli(root, args.php, extension)
    pdo_connections.cli(root, args.php, extension)
    pdo_transactions.cli(root, args.php, extension)
    pdo_schemas.cli(root, args.php, extension)
    pdo_locks.cli(root, args.php, extension)
    pdo_statements.cli(root, args.php, extension)
    pdo_io.cli(root, args.php, extension)
    pdo_mutations.cli(root, args.php, extension)
    mongodb_handlers.cli(root, args.php, extension)
    request_matchers.cli(root, args.php, extension)
    matcher_lists.cli(root, args.php, extension)
    matcher_patterns.cli(root, args.php, extension)
    uri_signer.cli(root, args.php, extension)
    url_guard.cli(root, args.php, extension)
    url_helper.cli(root, args.php, extension)
    cli(root, args.php, extension, args.authoritative)
    fpm(root, args.php_fpm, extension, args.authoritative, args.memcached_extension.resolve(strict=True) if args.memcached_extension else None, args.memcached_server, args.mongodb_extension.resolve(strict=True) if args.mongodb_extension else None, args.mongodb_server, args.php)
    subprocess.run(guard, cwd=root, check=True)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
        print("Lifecycle validation failed: " + str(error), file=sys.stderr)
        sys.exit(1)
