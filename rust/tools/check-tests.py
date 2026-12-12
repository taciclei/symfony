#!/usr/bin/env python3

import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import stat
import subprocess
import sys


def is_protected(path):
    parts = PurePosixPath(path).parts
    return any(part.lower() in ("tests", "fixtures") for part in parts) or (
        parts[-1] in ("phpunit", ".gitattributes")
        or parts[-1].startswith("phpunit") and ".xml" in parts[-1]
    )


def verify_file(path, mode, expected_hash):
    try:
        metadata = path.lstat()
        if mode == "120000":
            if not stat.S_ISLNK(metadata.st_mode):
                return "file type changed"
            data = os.fsencode(os.readlink(path))
        else:
            if not stat.S_ISREG(metadata.st_mode):
                return "file type changed"
            if bool(metadata.st_mode & 0o111) != (mode == "100755"):
                return "executable mode changed"
            data = path.read_bytes()
        actual_hash = hashlib.sha1(b"blob " + str(len(data)).encode() + b"\0" + data).hexdigest()
        return None if actual_hash == expected_hash else "content changed"
    except OSError as error:
        return str(error)


def main():
    root = Path(__file__).resolve().parents[2]
    baseline = json.loads((root / "rust/baseline.json").read_text())
    result = subprocess.run(
        ["git", "ls-tree", "-r", "-z", baseline["commit"]],
        cwd=root, capture_output=True, check=True,
    )
    checked = 0
    failures = []
    for entry in result.stdout.split(b"\0"):
        if not entry:
            continue
        metadata, raw_path = entry.split(b"\t", 1)
        path = os.fsdecode(raw_path)
        if not is_protected(path):
            continue
        mode, kind, expected_hash = metadata.decode().split()
        if kind != "blob":
            raise ValueError("Unsupported protected Git entry: " + path)
        checked += 1
        problem = verify_file(root / path, mode, expected_hash)
        if problem == "content changed" and mode != "120000":
            expected = subprocess.run(
                ["git", "cat-file", "--filters", baseline["commit"] + ":" + path],
                cwd=root, capture_output=True, check=True,
            ).stdout
            filtered_hash = hashlib.sha1(b"blob " + str(len(expected)).encode() + b"\0" + expected).hexdigest()
            problem = verify_file(root / path, mode, filtered_hash)
        if problem:
            failures.append(path + ": " + problem)
    if not checked:
        raise ValueError("No upstream tests found; refusing an empty integrity check.")
    if failures:
        for failure in failures:
            print(failure, file=sys.stderr)
        print(f"FAIL: {len(failures)} protected files differ from {baseline['commit']}.", file=sys.stderr)
        return 1
    print(f"OK: {checked} upstream test, fixture, PHPUnit and attribute files unchanged at {baseline['commit']}.")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as error:
        print("Integrity check failed: " + str(error), file=sys.stderr)
        sys.exit(1)
