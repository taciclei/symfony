"""Compare examples/shop_mysql with the same application in PHP, in benchmarks/symfony, and
with a database that is more or less far on the network.

python3 benchmarks/mysql.py compare --symfony DIRECTORY --server symfony-server [--requests 10000] [--seed 1]
python3 benchmarks/mysql.py measure --symfony DIRECTORY --server symfony-server [--rounds 5] [--delays 0 500 2000] [--clients 16 64]
python3 benchmarks/mysql.py relay [--delays 500 2000]

The options of sqlite.py have the same meaning. This starts a private MariaDB, with its own
files and port and without the configuration files of the machine: --mariadb is the directory of
its programs if they are not in the PATH.

"compare" sends the same random requests to each server, and compares the answers, the
databases, and the commands that the database receives. It also runs tests/shop_mysql.rs.
"measure" runs network.py for each delay, in microseconds: 0 is a direct connection, and the
others go through examples/relay.rs. "relay" measures this relay alone. All the files go to
target/mysql, or to --directory."""

import argparse
import contextlib
import os
import re
import shlex
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from pathlib import Path

from sqlite import APP, HERE, PHP, answer, compare, run

# The connections to the database of the servers, for each number of clients. A PHP worker has one.
CONNECTIONS = {16: (4, 16), 64: (16, 64)}
SETTINGS = ["--bind-address=127.0.0.1", "--skip-name-resolve", "--max-connections=500", "--character-set-server=utf8mb4", "--transaction-isolation=REPEATABLE-READ"]
ACCOUNT = {"Accept": "application/json", "Authorization": "Bearer jeton-essai", "Content-Type": "application/json"}
ORDER = b'{"email":"ada@example.com","lines":[{"sku":"A-1","quantity":2},{"sku":"B-2","quantity":1},{"sku":"C-3","quantity":4}],"note":"Bonjour"}'
REQUESTS = {
    "list of 30": ("GET", "/api/products?page=2&limit=30&sort=name", ACCOUNT, None),
    "product": ("GET", "/api/products/42", ACCOUNT, None),
    "order 201": ("POST", "/api/orders", ACCOUNT, ORDER),
    "invalid 422": ("POST", "/api/orders", ACCOUNT, b'{"email":"non","lines":[]}'),
}


def build(work):
    print("The programs...", flush=True)
    command = ["cargo", "build", "--release", "--locked", "--target-dir", str(work / "cargo")]
    for example in ("shop_mysql", "load", "relay"):
        command += ["--example", example]
    subprocess.run(command, cwd=APP, check=True)
    return work / "cargo" / "release" / "examples"


def free_port():
    with socket.socket() as one:
        one.bind(("127.0.0.1", 0))
        return one.getsockname()[1]


@contextlib.contextmanager
def background(command, port, **options):
    """Run a program until the end of the block, and wait for its port."""
    process = subprocess.Popen([str(part) for part in command], start_new_session=True, **options)
    try:
        for _ in range(600):
            if process.poll() is not None:
                sys.exit(f"{command[0]} has stopped.")
            with contextlib.suppress(OSError):
                socket.create_connection(("127.0.0.1", port), 1).close()
                break
            time.sleep(0.05)
        yield process
    finally:
        process.terminate()
        process.wait(60)


class Database:
    def __init__(self, options, directory):
        self.client = options.mariadb / "mariadb"
        self.directory = directory / "data"
        self.port = free_port()
        install = [options.mariadb / "mariadb-install-db", "--no-defaults", f"--datadir={self.directory}", "--auth-root-authentication-method=normal", "--skip-test-db"]
        subprocess.run(install, check=True, stdout=subprocess.DEVNULL)
        durable = f"--innodb-flush-log-at-trx-commit={1 if options.durable else 2}"
        self.command = [options.mariadb / "mariadbd", "--no-defaults", f"--datadir={self.directory}", "--socket=shop.sock", f"--port={self.port}", "--log-error=error.log", durable, *SETTINGS]

    def run(self, sql, database=""):
        command = [self.client, "--no-defaults", "--host=127.0.0.1", f"--port={self.port}", "--user=root", "--batch", "--skip-column-names", database]
        return subprocess.run([str(part) for part in command if part], input=sql, check=True, capture_output=True, text=True).stdout

    def create(self, name):
        """A new database for a server, so that all the orders have the same identifiers."""
        self.run(f"DROP DATABASE IF EXISTS {name}; CREATE DATABASE {name}")
        self.run((APP / "examples" / "shop_mysql" / "schema.sql").read_text(), name)

    def rows(self, name):
        orders = self.run("SELECT id, hex(email), hex(note) FROM orders ORDER BY id", name)
        lines = self.run("SELECT order_id, position, hex(sku), quantity FROM order_lines ORDER BY 1, 2", name)
        return orders.splitlines(), lines.splitlines()

    def heard(self, action):
        """The commands that the database receives during an action."""
        log = self.directory / "heard.log"
        log.write_text("")
        self.run("SET GLOBAL general_log_file = 'heard.log'; SET GLOBAL general_log = ON")
        action()
        self.run("SET GLOBAL general_log = OFF")
        commands = re.findall(r"\t *(\d+) ([A-Z][a-z]+(?: [a-z]+)?)\t(.*)", log.read_text())
        ours = {number for number, _, text in commands if "general_log" in text}
        # The client that starts the log is still leaving.
        return [f"{kind} {text}".strip() for number, kind, text in commands if number not in ours and kind != "Quit"]


def commands(options, programs, directory, port, counts):
    """The command of each server, and its database."""
    php = shutil.which(options.php)
    if not php:
        sys.exit(f"There is no program {options.php}.")
    check = "echo extension_loaded('pdo_mysql') ? 'yes' : 'no', extension_loaded('symfony_rust') ? ' EXTENSION' : '';"
    if (found := subprocess.run([php, "-r", check], check=True, capture_output=True, text=True).stdout) != "yes":
        sys.exit("PHP must load pdo_mysql, and not the extension." + found)
    symfony = options.symfony.resolve()
    settings = [part for setting in PHP for part in ("--php-arg", "-d", "--php-arg", setting)]

    def original(name, count, source, *more):
        database = f"SHOP_DATABASE=mysql:host=127.0.0.1;port={port};dbname={name};charset=utf8mb4"
        variables = [f"SYMFONY={source}", f"VENDOR={symfony}/vendor/autoload.php", f"CACHE={directory}/{name}-cache", database, "SHOP_USER=root", "SHOP_PASSWORD="]
        server = [options.server.resolve(), "--listen", "127.0.0.1:{port}", "--workers", count, "--php", php, *settings]
        return ["env", *variables, *server, *more, HERE / "symfony" / "worker.php"]

    servers = {}
    for count in counts:
        end = f"_{count}" if len(counts) > 1 else ""
        servers[f"symfony{end}"] = original(f"symfony{end}", count, symfony / "src")
        if options.extension:
            extension = f"extension={options.extension.resolve()}"
            servers[f"extension{end}"] = original(f"extension{end}", count, APP.parent.parent / "src", "--php-arg", "-d", "--php-arg", extension)
        servers[f"library{end}"] = [programs / "shop_mysql", f"mysql://root@127.0.0.1:{port}/library{end}", "127.0.0.1:{port}", count]
    return {name: shlex.join(map(str, command)) for name, command in servers.items()}


def same_commands(database, servers):
    """Whether the servers send the same commands. They have one connection, so the first
    requests have already prepared the statements."""
    same = True
    with run(servers) as connections:
        for connection in connections.values():
            for request in REQUESTS.values():
                answer(connection, request)
        for case, request in REQUESTS.items():
            found = {name: database.heard(lambda: answer(connection, request)) for name, connection in connections.items()}
            expected = found["symfony"]
            different = [name for name, commands in found.items() if commands != expected]
            print(f"{case}: {len(expected)} commands,", f"DIFFERENT: {found}" if different else "the same everywhere")
            for command in expected:
                print("   ", command)
            same = same and not different
    return same


def test(database):
    database.create("tests")
    url = f"mysql://root@127.0.0.1:{database.port}/tests"
    command = ["cargo", "test", "--quiet", "--locked", "--release", "--target-dir", str(database.directory.parent.parent / "cargo"), "--test", "shop_mysql", "--", "--ignored", "--test-threads=1"]
    return subprocess.run(command, cwd=APP, env={**os.environ, "SHOP_MYSQL": url}).returncode == 0


def measure(options, programs, directory, database, delay, clients):
    servers = commands(options, programs, directory, database.port, CONNECTIONS[clients])
    watch = f"database={database.process.pid}"
    with contextlib.ExitStack() as stack:
        if delay:
            port = free_port()
            relay = stack.enter_context(background([programs / "relay", f"127.0.0.1:{port}", f"127.0.0.1:{database.port}", delay], port))
            servers = commands(options, programs, directory, port, CONNECTIONS[clients])
            watch += f" relay={relay.pid}"
        for name in servers:
            database.create(name)
        print(f"\n{clients} clients, the database at + {delay} µs", flush=True)
        command = [sys.executable, str(HERE / "network.py"), str(programs / "load"), str(options.rounds)]
        command += [f"{name}={server}" for name, server in servers.items()]
        environment = {"TOKIO_WORKER_THREADS": "4", "QUIET": "2", "BUSY": "1", **os.environ, "CONNECTIONS": str(clients), "WATCH": watch}
        if subprocess.run(command, env=environment).returncode:
            sys.exit(1)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("action", choices=("compare", "measure", "relay"))
    parser.add_argument("--symfony", type=Path)
    parser.add_argument("--server", type=Path)
    parser.add_argument("--extension", type=Path)
    parser.add_argument("--php", default="php")
    parser.add_argument("--mariadb", type=Path, default=Path(shutil.which("mariadbd") or "mariadbd").parent)
    parser.add_argument("--directory", type=Path, default=APP / "target" / "mysql")
    parser.add_argument("--requests", type=int, default=10000)
    parser.add_argument("--seed", type=int, default=1)
    parser.add_argument("--rounds", type=int, default=5)
    parser.add_argument("--delays", type=int, nargs="+", default=[0, 500, 2000])
    parser.add_argument("--clients", type=int, nargs="+", default=list(CONNECTIONS), choices=CONNECTIONS)
    parser.add_argument("--durable", action="store_true", help="write each order to the disk before its answer")
    options = parser.parse_args()
    if options.action != "relay" and not (options.symfony and options.server):
        parser.error("--symfony and --server are required")
    work = options.directory.resolve()
    work.mkdir(parents=True, exist_ok=True)
    programs = build(work)
    if options.action == "relay":
        for delay in options.delays:
            subprocess.run([programs / "relay", "check", str(delay)], check=True)
        return 0
    with tempfile.TemporaryDirectory(dir=work) as name:
        directory = Path(name)
        database = Database(options, directory)
        with background(database.command, database.port) as database.process:
            print("MariaDB", database.run("SELECT version()").strip(), flush=True)
            if options.action == "measure":
                for clients in options.clients:
                    for delay in options.delays:
                        measure(options, programs, directory, database, delay, clients)
                return 0
            servers = commands(options, programs, directory, database.port, [1])
            for name in servers:
                database.create(name)
            same = compare(servers, database.rows, options.requests, options.seed)
            for name in servers:
                database.create(name)
            return 0 if all([same, same_commands(database, servers), test(database)]) else 1


if __name__ == "__main__":
    sys.exit(main())
