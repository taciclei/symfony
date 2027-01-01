"""Measure the memory that large bodies take in a server of the shop, or in examples/lists.rs.

python3 memory.py 'command with {port}' [MiB of each body] [requests at the same time]

Each body goes to a new server. The system gives its largest resident memory."""

import http.client
import os
import shlex
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor

HEADERS = {"Authorization": "Bearer jeton-essai", "Content-Type": "application/json"}
SIZE = int(float(sys.argv[2] if len(sys.argv) > 2 else 8) * 1024 * 1024)
REQUESTS = int(sys.argv[3]) if len(sys.argv) > 3 else 1
ORDER = '"email":"a@b.c","lines":[{"sku":"a","quantity":1}]}'
# The part that is repeated, what goes before it and after it.
BODIES = {
    "ignored numbers": ("0,", '{"x":[', '0],' + ORDER),
    "lists of one number": ("[0],", '{"x":[', '0],' + ORDER),
    "ignored properties": ('"a":0,', "{", ORDER),
    "one large text": ("a", '{"x":"', '",' + ORDER),
    "valid lines": ('{"sku":"a","quantity":1},', '{"email":"a@b.c","lines":[', '{"sku":"a","quantity":1}]}'),
    "invalid lines": ('{"sku":"","quantity":0},', '{"email":"a@b.c","lines":[', '{"sku":"a","quantity":1}]}'),
    "lines as an object": ('"%d":{"sku":"a","quantity":1},', '{"email":"a@b.c","lines":{', '"a":{"sku":"a","quantity":1}}}'),
    # These are only valid in examples/lists.rs.
    "empty objects": ("{},", '{"lines":[', "{}]}"),
    "small objects": ('{"sku":"a"},', '{"lines":[', "{}]}"),
    "small texts": ('"a",', '{"codes":[', '"a"]}'),
    "small lists": ("[0],", '{"groups":[', "[0]]}"),
    "small objects by name": ('"%d":{},', '{"lines":{', '"a":{}}}'),
}


def post(port, body):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=60)
    connection.request("POST", "/api/orders", body, HEADERS)
    response = connection.getresponse()
    response.read()
    return response.status


def fill(part, start, end):
    count = (SIZE - len(start) - len(end) - 1) // (len(part) + 5 * ("%d" in part))
    parts = (part % index for index in range(1000000, 1000000 + count)) if "%d" in part else [part * count]
    return start + "".join(parts) + end


def measure(port, body):
    """The status, the time in seconds and the memory in MiB."""
    process = subprocess.Popen(shlex.split(sys.argv[1].replace("{port}", str(port))), stdout=subprocess.DEVNULL)
    try:
        for _ in range(500):
            try:
                post(port, "{}")
                break
            except OSError:
                time.sleep(0.01)
        now = time.perf_counter()
        with ThreadPoolExecutor(REQUESTS) as clients:
            found = list(clients.map(lambda _: post(port, body), range(REQUESTS)))
        status = ", ".join(f"{found.count(one)} x {one}" for one in sorted(set(found)))
        seconds = time.perf_counter() - now
    finally:
        process.terminate()
        _, process.returncode, usage = os.wait4(process.pid, 0)
    # macOS counts in bytes, and Linux in KiB.
    return status, seconds, usage.ru_maxrss / (1048576 if sys.platform == "darwin" else 1024)


print("no body: %.0f MiB" % measure(18449, "{}")[2])
for index, (name, parts) in enumerate(BODIES.items()):
    body = fill(*parts)
    status, seconds, memory = measure(18450 + index, body)
    print(f"{name:20} {len(body) / 1048576:4.1f} MiB  {status}  {seconds * 1000:5.0f} ms  {memory:4.0f} MiB")
