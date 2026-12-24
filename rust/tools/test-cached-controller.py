#!/usr/bin/env python3
"""Compare cached routing through a Doctrine and Twig controller in fresh PHP processes."""

import argparse
import json
import os
from pathlib import Path
import subprocess
import tempfile


APP = Path(__file__).resolve().parents[1] / "mvc-runtime"


def run_shop(command, mode, directory, phase, preload):
    # Same-second resource edits depend on Config's content check outside reproducible builds.
    env = os.environ.copy()
    env.pop("SOURCE_DATE_EPOCH", None)
    process = subprocess.run(
        [*command, str(APP / "shop.php"), mode, directory, phase, "preload" if preload else "normal"],
        env=env, text=True, capture_output=True, timeout=60,
    )
    if process.returncode or process.stderr:
        raise RuntimeError(f"{mode} {phase} failed ({process.returncode})\n{process.stderr}{process.stdout}")
    result = json.loads(process.stdout)
    if not isinstance(result, list) or len(result) != 3:
        raise RuntimeError(f"Unexpected {mode} {phase} result: {result!r}")
    return result


def compare(commands, modes, preload):
    results = []
    with tempfile.TemporaryDirectory(prefix="sf-cached-shop-") as directory:
        for index, phase in enumerate(("cold", "warm", "change", "reuse")):
            mode = modes[index % len(modes)]
            results.append(run_shop(commands[mode], mode, directory, phase, preload))
    cold, warm, changed, reused = results
    if cold != warm or changed != reused:
        raise RuntimeError(f"{modes}: warming the cache changed a response, persisted data or cache file")
    if any(old == new for old, new in zip(cold, changed)):
        raise RuntimeError(f"{modes}: the route edit did not change both caches and the request transcript")
    return results


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--preload", action="store_true")
    args = parser.parse_args()
    base = [args.php, "-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=1",
            "-d", "opcache.revalidate_freq=0", "-d", "opcache.file_update_protection=2"]
    if args.preload:
        base += ["-d", f"opcache.preload={APP / 'preload.php'}"]
    commands = {"php": base, "rust": [*base, "-d", f"extension={args.extension.resolve(strict=True)}"]}
    expected = compare(commands, ("php",), args.preload)
    for modes in (("rust",), ("php", "rust"), ("rust", "php")):
        if expected != compare(commands, modes, args.preload):
            raise RuntimeError(f"{modes}: route caches, responses or persisted data differ from PHP")
    print("MATCH: cached controllers (Doctrine ORM, Twig and SQLite), 4 cache phases, 4 backend sequences")


if __name__ == "__main__":
    main()
