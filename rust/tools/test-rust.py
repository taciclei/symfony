#!/usr/bin/env python3

import os
from pathlib import Path
import re
import subprocess
import sys


def main():
    root = Path(__file__).resolve().parents[2]
    env = dict(os.environ, CC="/usr/bin/cc")
    command = ["cargo", "test", "--manifest-path", "rust/Cargo.toml", "--locked", "--lib", "--", "--color", "never"]
    print("+ " + " ".join(command), flush=True)
    # Cargo succeeds on an empty library test target. Require a completed
    # libtest report and keep both compiler and assertion failures visible.
    count = None
    with subprocess.Popen(command, cwd=root, env=env, stdout=subprocess.PIPE, text=True) as process:
        for line in process.stdout:
            print(line, end="", flush=True)
            match = re.match(
                r"^test result: ok\. ([1-9][0-9]*) passed; 0 failed; 0 ignored; 0 measured; 0 filtered out;",
                line,
            )
            if match:
                count = match[1]
        if process.wait():
            raise subprocess.CalledProcessError(process.returncode, command)
    if count is None:
        raise RuntimeError("Missing or incomplete Rust unit test results.")
    if summary := env.get("GITHUB_STEP_SUMMARY"):
        with open(summary, "a") as output:
            print(f"### Rust unit tests\n\n{count} passed, none ignored or filtered.", file=output)


if __name__ == "__main__":
    try:
        main()
    except (OSError, RuntimeError, subprocess.CalledProcessError) as error:
        print("Rust unit tests failed: " + str(error), file=sys.stderr)
        sys.exit(1)
