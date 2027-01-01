"""Compare servers of the shop on the local network, with the client examples/load.rs.

python3 network.py LOAD ROUNDS 'name=command' ...

"{port}" is replaced in each command. The servers run one after the other in each
round. The processor time is the one of the server and its children, so it does
not depend on the client, unlike the number of requests per second.

With SAMPLE=1, on macOS, a last round measures the part of the processor time that
is spent in the library libsqlite3, which each server must load. It includes the
calls of the system that SQLite makes, and not the code of its drivers."""

import os
import re
import shlex
import signal
import statistics
import subprocess
import sys
import time
import urllib.request

ORDER = '{"email":"ada@example.com","lines":[{"sku":"A-1","quantity":2},{"sku":"B-2","quantity":1},{"sku":"C-3","quantity":4}],"note":"Bonjour"}'
INVALID = '{"email":"non","lines":[{"sku":"","quantity":-2}]}'
CASES = {
    "list of 30": ("GET", "/api/products?page=2&limit=30&sort=name", 200, ""),
    "product": ("GET", "/api/products/42", 200, ""),
    "order 201": ("POST", "/api/orders", 201, ORDER),
    "invalid 422": ("POST", "/api/orders", 422, INVALID),
}
CONNECTIONS, SECONDS = 16, 3
HEADERS = {"Authorization": "Bearer jeton-essai", "Accept": "application/json", "Content-Type": "application/json"}
load, rounds, servers = sys.argv[1], int(sys.argv[2]), dict(text.split("=", 1) for text in sys.argv[3:])
started = []


def answer(port, case):
    method, path, _, body = CASES[case]
    request = urllib.request.Request(f"http://127.0.0.1:{port}{path}", method=method, headers=HEADERS, data=body.encode() or None)
    try:
        response = urllib.request.urlopen(request, timeout=10)
    except urllib.error.HTTPError as error:
        response = error
    names = ("content-type", "cache-control", "location", "vary")
    return response.status, [response.headers[name] for name in names], response.read()


def start(name, port):
    """Start a server, and give its process and the time of its first answer."""
    now = time.perf_counter()
    process = subprocess.Popen(shlex.split(servers[name].replace("{port}", str(port))), stdout=subprocess.DEVNULL, start_new_session=True)
    started.append(process)
    while True:
        try:
            if answer(port, "product")[0] == 200:
                return process, time.perf_counter() - now
        except OSError:
            assert process.poll() is None, name
        time.sleep(0.0005)


def family(process):
    """The identifier, parent, processor time and memory of a server and its children."""
    lines = subprocess.run(["ps", "-A", "-o", "pid=,ppid=,time=,rss="], capture_output=True, text=True).stdout.split("\n")
    rows = [line.split() for line in lines if line]
    found, known = {str(process.pid)}, 0
    while len(found) > known:
        known = len(found)
        found |= {pid for pid, parent, *_ in rows if parent in found}
    return [row for row in rows if row[0] in found]


def usage(process):
    """The processor time in seconds and the resident memory in MiB, with the children."""
    seconds = memory = 0
    for _, _, spent, resident in family(process):
        parts = [float(part) for part in spent.split(":")]
        seconds += sum(part * 60**power for power, part in enumerate(reversed(parts)))
        memory += int(resident) / 1024
    return seconds, memory


# The system calls of a thread that waits, without the processor.
WAITING = {"kevent", "kevent64", "poll", "select", "__select", "read", "__recvfrom", "__recvmsg", "__accept", "__wait4", "nanosleep", "__semwait_signal", "__psynch_cvwait",
           "__psynch_mutexwait", "__ulock_wait", "__ulock_wait2", "semaphore_wait_trap", "semaphore_timedwait_trap", "mach_msg2_trap", "__workq_kernreturn", "sigsuspend", "__sigsuspend", "swtch_pri"}


def sampled(text):
    """Count the samples of sample(1): in SQLite, all with the processor, and waiting in SQLite."""
    lines = re.findall(r"^( {4}[ +!:|]*)(\d+) (.+?)  \(in (.+?)\)", text.split("Call graph:")[1].split("Total number in stack")[0], re.M)
    counts, stack = [0, 0, 0], []
    for index, (indent, count, name, library) in enumerate(lines):
        while stack and stack[-1][0] >= len(indent):
            stack.pop()
        inside = "libsqlite3" in library or bool(stack and stack[-1][1])
        stack.append((len(indent), inside))
        own = int(count)
        for deeper, other, *_ in lines[index + 1 :]:
            if len(deeper) <= len(indent):
                break
            own -= int(other) * (len(deeper) == len(indent) + 2)
        if name not in WAITING:
            counts[0] += own * inside
            counts[1] += own
        else:
            counts[2] += own * inside
    return counts


def stop(process):
    process.send_signal(signal.SIGINT)
    process.wait(20)


try:
    port, running, memory = 18310, {}, {}
    for name in servers:
        times = []
        for _ in range(6):
            port += 1
            process, elapsed = start(name, port)
            times.append(elapsed * 1000)
            if len(times) < 6:
                stop(process)
        running[name] = process, port
        memory[name] = [usage(process)[1]]
        # The first start reads the files from the disk.
        print(f"{name:24} first answer after {statistics.median(times[1:]):7.1f} ms", flush=True)
    for case in CASES:
        answers = {name: answer(port, case) for name, (_, port) in running.items()}
        for name, found in answers.items():
            assert found == next(iter(answers.values())), (case, name, found)
    print("the same status, headers and body everywhere", flush=True)
    results = {}
    for turn in range(rounds + 1):
        for case, (method, path, status, body) in CASES.items():
            for name in list(servers)[turn % len(servers):] + list(servers)[: turn % len(servers)]:
                process, port = running[name]
                before = usage(process)[0]
                seconds = SECONDS if turn else 1
                output = subprocess.run([load, f"127.0.0.1:{port}", str(CONNECTIONS), str(seconds), method, path, str(status), body], capture_output=True, text=True)
                assert output.returncode == 0, (name, case, output.stderr)
                count, rate, median, last = map(float, output.stdout.split())
                spent = (usage(process)[0] - before) / count * 1e6
                if turn:  # The first round only warms the servers.
                    results.setdefault((case, name), []).append((rate, spent, median, last))
    for name, (process, _) in running.items():
        memory[name].append(usage(process)[1])
    for case in CASES:
        for name in servers:
            rate, spent, median, last = (statistics.median(values) for values in zip(*results[case, name]))
            low, high = (function(values[0] for values in results[case, name]) for function in (min, max))
            print(f"{case:12} {name:24} {rate:8.0f} req/s [{low:.0f}-{high:.0f}] {spent:7.1f} µs CPU  p50 {median:6.0f} µs  p99 {last:6.0f} µs")
    if os.environ.get("SAMPLE"):
        for case, (method, path, status, body) in CASES.items():
            for name, (process, port) in running.items():
                client = subprocess.Popen([load, f"127.0.0.1:{port}", str(CONNECTIONS), "60", method, path, str(status), body], stdout=subprocess.DEVNULL)
                time.sleep(1)
                samples = [subprocess.Popen(["sample", pid, str(SECONDS), "1", "-mayDie"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True) for pid, *_ in family(process)]
                texts = [sample.communicate()[0] for sample in samples]
                assert client.poll() is None, (name, case)
                client.terminate()
                client.wait()
                inside, total, waiting = map(sum, zip(*map(sampled, texts)))
                spent = statistics.median(values[1] for values in results[case, name])
                print(f"{case:12} {name:24} SQLite {inside / total * 100:5.1f}% of the processor, {spent * inside / total:6.1f} µs  ({inside} of {total} samples, and {waiting} waiting)", flush=True)
    for name, (before, after) in memory.items():
        print(f"{name:24} {before:6.1f} MiB at the start, {after:6.1f} MiB after the load")
finally:
    for process in started:
        if process.poll() is None:
            stop(process)
