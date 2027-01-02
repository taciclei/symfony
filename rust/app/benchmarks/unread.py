"""Measure the memory that the responses take in a server when its clients do not read them.

python3 unread.py 'command with {port}' [clients] [KiB of each response] [POST]

The command is the server of examples/lists.rs, which makes responses of any size. With
POST, it is the one of the shop: the response has the validation errors of a wrong body of
this size. Each client reads its status, then nothing until all the others have theirs."""

import os
import resource
import shlex
import socket
import subprocess
import sys
import time

CLIENTS = int(sys.argv[2]) if len(sys.argv) > 2 else 400
SIZE = int(sys.argv[3]) if len(sys.argv) > 3 else 1024
POST = len(sys.argv) > 4
PORT = 18470
HEAD = "Host: a\r\nConnection: close\r\nAuthorization: Bearer jeton-essai\r\nContent-Type: application/json\r\n"


def request(size):
    if not POST:
        return f"GET /api/texts/{size} HTTP/1.1\r\n{HEAD}\r\n".encode()
    # A small body for the small response.
    body = '{"email":"a@b.c","lines":[%s0]}' % ("0," * (size * 512 if size > 1 else 1))
    return f"POST /api/orders HTTP/1.1\r\n{HEAD}Content-Length: {len(body)}\r\n\r\n{body}".encode()


def connect(size):
    client = socket.socket()
    # The system also keeps a part of the responses. This makes it smaller.
    client.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 16384)
    client.settimeout(60)
    client.connect(("127.0.0.1", PORT))
    client.sendall(request(size))
    return client, client.recv(12, socket.MSG_WAITALL)


def finish(client):
    """Whether the rest of the response is whole."""
    parts = []
    try:
        while part := client.recv(1 << 20):
            parts.append(part)
    except OSError:
        pass
    client.close()
    head, _, body = b"".join(parts).partition(b"\r\n\r\n")
    return f"content-length: {len(body)}\r\n".encode() in head + b"\r\n"


def memory(process):
    return int(subprocess.check_output(["ps", "-o", "rss=", "-p", str(process.pid)])) / 1024


files = resource.getrlimit(resource.RLIMIT_NOFILE)[1]
resource.setrlimit(resource.RLIMIT_NOFILE, (min(files, 4096), files))
process = subprocess.Popen(shlex.split(sys.argv[1].replace("{port}", str(PORT))), stderr=subprocess.DEVNULL)
try:
    for _ in range(500):
        try:
            finish(connect(1)[0])
            break
        except OSError:
            time.sleep(0.01)
    print(f"before: {memory(process):.0f} MiB")
    clients = [connect(SIZE) for _ in range(CLIENTS)]
    now = time.perf_counter()
    small, status = connect(1)
    print(f"with {CLIENTS} clients that read nothing: {memory(process):.0f} MiB")
    print(f"a small response: {status.decode()[9:]}, whole: {finish(small)}, {(time.perf_counter() - now) * 1000:.1f} ms")
    found = [(status.decode()[9:] or "no answer", finish(client)) for client, status in clients]
    for status, whole in sorted(set(found)):
        print(f"{found.count((status, whole))} x {status}, {'whole' if whole else 'cut'}")
finally:
    process.terminate()
    _, process.returncode, usage = os.wait4(process.pid, 0)
# macOS counts in bytes, and Linux in KiB.
print(f"at most: {usage.ru_maxrss / (1048576 if sys.platform == 'darwin' else 1024):.0f} MiB")
