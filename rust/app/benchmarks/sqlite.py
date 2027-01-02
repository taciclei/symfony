"""Compare examples/shop_sqlite with the same application in PHP, in benchmarks/symfony.

python3 benchmarks/sqlite.py compare --symfony DIRECTORY --server symfony-server [--requests 10000] [--seed 1]
python3 benchmarks/sqlite.py measure --symfony DIRECTORY --server symfony-server [--rounds 5]

DIRECTORY is a clone of the original Symfony after "composer install", and the server is
the program of rust/server. --extension adds a server with this library of the extension,
which runs with the PHP files of this repository.

"compare" sends the same random requests to each server, and compares the answers, then the
databases. "measure" runs network.py. All the files go to target/sqlite: this compiles one
SQLite there, and every server loads it. PHP must load SQLite as a shared library."""

import argparse
import contextlib
import http.client
import json
import os
import random
import shlex
import shutil
import signal
import sqlite3
import subprocess
import sys
import tempfile
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
APP = HERE.parent
WORK = APP / "target" / "sqlite"
MAC = sys.platform == "darwin"
# The options of libsqlite3-sys, and the one of .cargo/config.toml.
OPTIONS = """CORE DEFAULT_FOREIGN_KEYS=1 ENABLE_API_ARMOR ENABLE_COLUMN_METADATA ENABLE_DBSTAT_VTAB ENABLE_FTS3 ENABLE_FTS3_PARENTHESIS ENABLE_FTS5
ENABLE_JSON1 ENABLE_LOAD_EXTENSION=1 ENABLE_RTREE ENABLE_STAT4 SOUNDEX THREADSAFE=1 USE_URI DEFAULT_MEMSTATUS=0""".split()
PHP = ["opcache.enable=1", "opcache.enable_cli=1", "opcache.validate_timestamps=0", "memory_limit=512M", "variables_order=EGPCS", "error_reporting=24575", *os.environ.get("EXTRA_PHP", "").split()]


def build():
    """Compile SQLite as a shared library, then the programs that load it."""
    metadata = subprocess.run(["cargo", "metadata", "--format-version", "1", "--locked"], cwd=APP, check=True, capture_output=True, text=True).stdout
    package = next(one for one in json.loads(metadata)["packages"] if one["name"] == "libsqlite3-sys")
    source = Path(package["manifest_path"]).parent / "sqlite3"
    libraries = WORK / "lib"
    libraries.mkdir(parents=True, exist_ok=True)
    flags = [f"-DSQLITE_{option}" for option in OPTIONS] + ["-DHAVE_USLEEP=1", "-DHAVE_ISNAN", "-D_POSIX_THREAD_SAFE_FUNCTIONS"]
    name = "libsqlite3.dylib" if MAC else "libsqlite3.so.0"
    # PHP refuses a library that says to be older than the one it was linked with.
    kind = ["-dynamiclib", "-install_name", name, "-compatibility_version", "9.0.0", "-current_version", "9.6.0"] if MAC else ["-shared", "-fPIC", f"-Wl,-soname,{name}", "-lm", "-ldl", "-lpthread"]
    print(f"SQLite {package['version']}, then the programs...", flush=True)
    subprocess.run([os.environ.get("CC", "cc"), "-O3", *flags, "-o", str(libraries / name), str(source / "sqlite3.c"), *kind], check=True)
    if not MAC and not (libraries / "libsqlite3.so").exists():
        (libraries / "libsqlite3.so").symlink_to(name)
    linked = {"LIBSQLITE3_SYS_USE_PKG_CONFIG": "1", "SQLITE3_LIB_DIR": str(libraries), "SQLITE3_INCLUDE_DIR": str(source)}
    command = ["cargo", "build", "--release", "--locked", "--target-dir", str(WORK / "cargo")]
    for example in ("shop_sqlite", "witness_sqlite", "load"):
        command += ["--example", example]
    subprocess.run(command, cwd=APP, env={**os.environ, **linked}, check=True)
    return libraries, WORK / "cargo" / "release" / "examples"


def commands(options, libraries, programs, directory):
    """The command of each server, and its own database."""
    loads = f"{'DYLD' if MAC else 'LD'}_LIBRARY_PATH={libraries}"
    php = shutil.which(options.php)
    if not php:
        sys.exit(f"There is no program {options.php}.")
    check = "echo implode(' ', (new PDO('sqlite::memory:'))->query('PRAGMA compile_options')->fetchAll(PDO::FETCH_COLUMN)), extension_loaded('symfony_rust') ? ' EXTENSION' : '';"
    found = subprocess.run(["env", loads, php, "-r", check], check=True, capture_output=True, text=True).stdout.split()
    if "DEFAULT_MEMSTATUS=0" not in found:
        sys.exit("PHP does not load the SQLite of target/sqlite/lib.")
    if "EXTENSION" in found:
        sys.exit("PHP must not load the extension by default.")
    symfony = options.symfony.resolve()
    settings = [part for setting in PHP for part in ("--php-arg", "-d", "--php-arg", setting)]

    def original(name, source, *more):
        variables = [f"SYMFONY={source}", f"VENDOR={symfony}/vendor/autoload.php", f"CACHE={directory}/{name}-cache", f"SHOP_DATABASE={directory}/{name}.sqlite"]
        server = [options.server.resolve(), "--listen", "127.0.0.1:{port}", "--workers", "4", "--php", php, *settings]
        return ["env", loads, *variables, *server, *more, HERE / "symfony" / "worker.php"]

    servers = {name: ["env", loads, programs / program, f"{directory}/{name}.sqlite", "127.0.0.1:{port}"] for name, program in (("library", "shop_sqlite"), ("witness", "witness_sqlite"))}
    if options.extension:
        servers["extension"] = original("extension", APP.parent.parent / "src", "--php-arg", "-d", "--php-arg", f"extension={options.extension.resolve()}")
    servers["symfony"] = original("symfony", symfony / "src")
    schema = (APP / "examples" / "shop_sqlite" / "schema.sql").read_text()
    for name in servers:
        connection = sqlite3.connect(f"{directory}/{name}.sqlite")
        connection.executescript(schema)
        connection.close()
    return {name: shlex.join(map(str, command)) for name, command in servers.items()}


class Requests:
    """Random requests without the differences that the README lists: an error is always in
    JSON here, and the page after the last integer is an error 500."""

    TEXTS = ["", "a", "ada@example.com", "é", "x" * 20, "x" * 21, "é" * 20, "<&>\"'/\\", "0", "😀", "a\nb", "A-1", "a'b", "'); DROP TABLE orders; --", "a\0b", ","]
    NUMBERS = [0, 1, 2, -1, 5, 2**63 - 1, -(2**63), 1.5, "3", None, True, 1.0]
    IDS = [1, 2, 42, 999, 1000, 1001, 0, 5000, 2**63 - 1, 2**63, "007", "x"]
    FILTERS = {
        "page": [1, 2, 3, 10, 33, 34, 35, 500, 0, -1, 2**62, 2**57, "x", ""],
        "limit": [1, 2, 29, 30, 31, 99, 100, 101, 0, "1.5"],
        "sort": ["name", "price", "price", "id", ""],
    }

    def __init__(self, seed):
        self.random = random.Random(seed)

    def order(self):
        chance, choice, number = self.random.random, self.random.choice, self.random.randint
        if chance() < 0.5:
            skus = [text for text in self.TEXTS if 0 < len(text) <= 20]
            return {"email": "ada@example.com", "lines": [{"sku": choice(skus), "quantity": number(1, 2 ** number(1, 62))} for _ in range(number(1, 12))]}
        lines = [{"sku": choice(["A-1"] * 3 + self.TEXTS), "quantity": choice([1, 2, 3, 4] * 3 + self.NUMBERS)} for _ in range(choice([0, 1, 1, 2, 3, 3, 12]))]
        order = {"email": choice(["ada@example.com"] * 6 + self.TEXTS), "lines": lines}
        if chance() < 0.6:
            order["note"] = choice([None, "Bonjour", "n" * 200, "n" * 201] + self.TEXTS)
        if chance() < 0.1:
            order.pop(choice(list(order)))
        return order

    def next(self):
        chance, choice = self.random.random, self.random.choice
        headers = {"Accept": "application/json"}
        if chance() < 0.97:
            headers["Authorization"] = "Bearer " + choice(["jeton-essai"] * 30 + ["other"])
        kind = chance()
        if kind < 0.3:
            return "GET", f"/api/products/{choice([*self.IDS, self.random.randint(1, 1000)])}", headers, None
        if kind < 0.6:
            filters = [f"{name}={choice(values)}" for name, values in self.FILTERS.items() if chance() < 0.75]
            self.random.shuffle(filters)
            return "GET", "/api/products" + "?" * bool(filters) + "&".join(filters), headers, None
        headers["Content-Type"] = "application/json"
        body = json.dumps(self.order(), ensure_ascii=chance() < 0.5).encode()
        return "POST", "/api/orders", headers, body[:-3] if chance() < 0.03 else body


# What depends on the server, and not on the application.
SERVER = {"date", "connection", "content-length", "transfer-encoding", "server", "x-powered-by"}


def answer(connection, request):
    connection.request(request[0], request[1], body=request[3], headers=request[2])
    response = connection.getresponse()
    body = response.read()
    if response.status >= 400:
        # A type has its Rust name in a message of the library.
        body = body.replace(rb"Shop\\", b"")
    headers = {name.lower(): value for name, value in response.getheaders()}
    return response.status, {name: value for name, value in headers.items() if name not in SERVER}, body


@contextlib.contextmanager
def run(servers):
    """Start the servers, and give a connection to each of them."""
    started, connections = [], {}
    try:
        for port, (name, command) in enumerate(servers.items(), 18710):
            process = subprocess.Popen(shlex.split(command.replace("{port}", str(port))), stdout=subprocess.DEVNULL, start_new_session=True)
            started.append(process)
            for _ in range(600):
                try:
                    connections[name] = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
                    answer(connections[name], ("GET", "/", {}, None))
                    break
                except OSError:
                    if process.poll() is not None:
                        break
                    time.sleep(0.05)
            else:
                sys.exit(f"The server {name} does not answer.")
            if process.poll() is not None:
                sys.exit(f"The server {name} has stopped.")
        yield connections
    finally:
        for process in started:
            if process.poll() is None:
                process.send_signal(signal.SIGINT)
                process.wait(20)


def compare(servers, rows, count, seed):
    """Whether the answers and the databases are the same. The witness only knows a few requests.
    "rows" gives the orders and the lines that a server saved."""
    servers = {name: command for name, command in servers.items() if name != "witness"}
    requests, statuses, differences = Requests(seed), {}, {name: 0 for name in servers}
    with run(servers) as connections:
        for _ in range(count):
            request = requests.next()
            answers = {name: answer(connection, request) for name, connection in connections.items()}
            expected = answers["symfony"]
            statuses[expected[0]] = statuses.get(expected[0], 0) + 1
            for name, found in answers.items():
                if found != expected:
                    differences[name] += 1
                    if differences[name] <= 5:
                        print("DIFFERENCE", name, request, expected, found, sep="\n  ")
    saved = {name: rows(name) for name in servers}
    same = all(found == saved["symfony"] for found in saved.values())
    print(f"seed {seed}:", ", ".join(f"{statuses[status]} x {status}" for status in sorted(statuses)))
    print("different answers:", ", ".join(f"{name} {number}" for name, number in differences.items() if name != "symfony"))
    print("orders and lines:", *map(len, saved["symfony"]), "- the same databases" if same else "- DIFFERENT databases")
    return same and not any(differences.values())


def rows(path):
    connection = sqlite3.connect(path)
    found = [connection.execute(f"SELECT * FROM {table} ORDER BY 1, 2").fetchall() for table in ("orders", "order_lines")]
    connection.close()
    return found


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("action", choices=("compare", "measure"))
    parser.add_argument("--symfony", type=Path, required=True)
    parser.add_argument("--server", type=Path, required=True)
    parser.add_argument("--extension", type=Path)
    parser.add_argument("--php", default="php")
    parser.add_argument("--requests", type=int, default=10000)
    parser.add_argument("--seed", type=int, default=1)
    parser.add_argument("--rounds", type=int, default=5)
    options = parser.parse_args()
    libraries, programs = build()
    with tempfile.TemporaryDirectory(dir=WORK) as directory:
        servers = commands(options, libraries, programs, directory)
        if options.action == "compare":
            return 0 if compare(servers, lambda name: rows(f"{directory}/{name}.sqlite"), options.requests, options.seed) else 1
        command = [sys.executable, str(HERE / "network.py"), str(programs / "load"), str(options.rounds)]
        command += [f"{name}={server}" for name, server in servers.items()]
        return subprocess.run(command, env={"TOKIO_WORKER_THREADS": "4", **os.environ}).returncode


if __name__ == "__main__":
    sys.exit(main())
