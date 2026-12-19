#!/usr/bin/env python3
"""Make the pinned test baseline available in a shallow CI checkout."""

import json
from pathlib import Path
import re
import subprocess


def ensure_baseline(root, commit):
    if not isinstance(commit, str) or not re.fullmatch(r"[0-9a-f]{40}", commit):
        raise ValueError("Expected the full Git commit ID in rust/baseline.json.")

    # The PR merge commit normally has the pinned branch tip as a parent.
    probe = ["git", "cat-file", "-e", commit + "^{commit}"]
    if subprocess.run(probe, cwd=root, stderr=subprocess.DEVNULL).returncode == 0:
        return

    subprocess.run([
        "git", "fetch", "--no-tags", "--no-recurse-submodules", "--no-write-fetch-head",
        "--depth=1", "origin", commit,
    ], cwd=root, check=True)
    subprocess.run(probe, cwd=root, check=True)


if __name__ == "__main__":
    root = Path(__file__).resolve().parents[2]
    ensure_baseline(root, json.loads((root / "rust/baseline.json").read_text())["commit"])
