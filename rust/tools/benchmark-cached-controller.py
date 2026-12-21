"""Time the same 18-request storefront sequence with pinned Symfony and the release extension."""

import argparse
import json
import math
from pathlib import Path
import shutil
import statistics
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
APP = ROOT / "rust/mvc-runtime"
BENCH = ROOT / "rust/benchmarks/cached-controller.php"


def reference(directory, commit):
    # The repository excludes Contracts from its root distribution archive.
    contracts = directory / "src/Symfony/Contracts"
    for tree, files, dest in ((commit, ["src", "composer.json", "LICENSE"], directory),
                              (commit + ":src/Symfony/Contracts", [], contracts)):
        dest.mkdir(exist_ok=True, parents=True)
        with tempfile.TemporaryFile() as archive:
            subprocess.run(["git", "archive", "--format=tar", tree, *files], cwd=ROOT, stdout=archive, check=True)
            archive.seek(0)
            subprocess.run(["tar", "-xf", "-"], cwd=dest, stdin=archive, check=True)
    app = directory / "rust/mvc-runtime"
    app.mkdir(parents=True)
    for name in ("composer.json", "composer.lock", "shop.php", "preload.php"):
        shutil.copyfile(APP / name, app / name)
    subprocess.run(["composer", "install", "--no-plugins", "--no-scripts", "--no-interaction",
                    "--no-progress", "--quiet"], cwd=app, check=True)
    return app


def sample(args, app, mode):
    command = [args.php, "-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=1",
               "-d", "opcache.revalidate_freq=0", "-d", "opcache.file_update_protection=2"]
    if args.preload:
        command += ["-d", f"opcache.preload={app / 'preload.php'}"]
    if mode == "rust":
        command += ["-d", f"extension={args.extension}"]
    with tempfile.TemporaryDirectory(prefix="sf-shop-cache-") as directory:
        command += [str(BENCH), mode, directory, "cold", "preload" if args.preload else "normal",
                    str(app), str(args.iterations)]
        run = subprocess.run(command, cwd=ROOT, text=True, capture_output=True, timeout=300)
    if run.returncode or run.stderr:
        raise RuntimeError(f"{mode} benchmark failed\n{run.stderr}{run.stdout}")
    elapsed, transcript = json.loads(run.stdout)
    if not math.isfinite(elapsed) or elapsed <= 0 or len(transcript) != 3:
        raise ValueError(f"Invalid {mode} timing or result")
    return elapsed, transcript


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--preload", action="store_true")
    parser.add_argument("--rounds", type=int, default=25)
    parser.add_argument("--iterations", type=int, default=36)
    parser.add_argument("--json", type=Path)
    args = parser.parse_args()
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")
    args.extension = args.extension.resolve(strict=True)
    commit = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    results = {"php": [], "rust": []}
    expected = None
    with tempfile.TemporaryDirectory(prefix="sf-shop-php-") as tmp:
        pinned = reference(Path(tmp).resolve(), commit)
        for index in range(args.rounds):
            for mode in (("rust", "php") if index % 2 else ("php", "rust")):
                elapsed, transcript = sample(args, pinned if mode == "php" else APP, mode)
                if expected is None:
                    expected = transcript
                if transcript != expected:
                    raise RuntimeError("Cache files, responses or persisted data differ across samples.")
                results[mode].append(elapsed)
    if args.json:
        args.json.write_text(json.dumps({"reference": commit, "preload": args.preload, "iterations": args.iterations,
                                        "samples_ns": results, "digests": expected}, indent=2) + "\n")
    php, rust = [statistics.median(results[key]) / 1e6 for key in ("php", "rust")]
    wins = sum(r < p for p, r in zip(results["php"], results["rust"]))
    print(f"18 requests, PHP {php:.3f} ms, Rust {rust:.3f} ms, Rust/PHP {rust/php:.3f}, "
          f"lower native time in {wins}/{args.rounds} rounds")
    return 0 if rust < php else 1


if __name__ == "__main__":
    sys.exit(main())
