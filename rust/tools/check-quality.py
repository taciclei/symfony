#!/usr/bin/env python3

import argparse
import os
from pathlib import Path
import shutil
import subprocess
import sys


def executable(name):
    path = shutil.which(name)
    if path is None:
        raise FileNotFoundError("Executable not found: " + name)
    return str(Path(path).resolve())


def main():
    parser = argparse.ArgumentParser(description="Run the Rust quality gates and unchanged Symfony tests.")
    parser.add_argument("--php", default="php")
    parser.add_argument("--php-config", default="php-config")
    parser.add_argument("--cargo-deny", default="cargo-deny")
    args = parser.parse_args()
    args.php = executable(args.php)
    args.php_config = executable(args.php_config)
    args.cargo_deny = executable(args.cargo_deny)
    root = Path(__file__).resolve().parents[2]
    env = dict(os.environ, CC="/usr/bin/cc", PHP_CONFIG=args.php_config, RUSTDOCFLAGS="-D warnings")
    manifest = ["--manifest-path", "rust/Cargo.toml"]
    extension = root / "rust/target/release" / ("libsymfony_rust.dylib" if sys.platform == "darwin" else "libsymfony_rust.so")
    commands = [
        [sys.executable, "rust/tools/check-tests.py"],
        ["cargo", "fmt", *manifest, "--check"],
        ["cargo", "clippy", *manifest, "--locked", "--all-targets", "--", "-D", "warnings"],
        ["cargo", "doc", *manifest, "--locked", "--no-deps"],
        [args.cargo_deny, *manifest, "--config", "rust/deny.toml", "--locked", "check"],
        ["cargo", "build", *manifest, "--locked", "--release"],
        [sys.executable, "-m", "unittest", "discover", "-s", "rust/tests", "-p", "test_*.py", "-v"],
        [sys.executable, "rust/tools/test-event-dispatcher.py", "--php", args.php, "--extension", str(extension)],
    ]
    for command in commands:
        print("+ " + " ".join(command), flush=True)
        subprocess.run(command, cwd=root, env=env, check=True)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, subprocess.CalledProcessError) as error:
        print("Quality gate failed: " + str(error), file=sys.stderr)
        sys.exit(1)
