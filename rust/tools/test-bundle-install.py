#!/usr/bin/env python3
"""Exercise a FrameworkBundle application installed from separate Composer packages."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
RUNTIME = ROOT / "rust/bundle-runtime"
FLAGS = ["--no-plugins", "--no-scripts", "--no-progress", "--no-interaction"]
COMPONENTS = {
    "config", "dependency-injection", "event-dispatcher",
    "http-foundation", "http-kernel", "routing",
}


def run(cwd, command, *, missing=None, offline=False):
    env = os.environ.copy()
    if offline:
        env["COMPOSER_DISABLE_NETWORK"] = "1"
    completed = subprocess.run(command, cwd=cwd, env=env, capture_output=True, text=True, timeout=240)
    output = completed.stdout + completed.stderr
    if missing is not None:
        if completed.returncode and missing in output:
            return
        raise RuntimeError(f"Expected a failure mentioning {missing} from {command}\n{output}")
    if completed.returncode or any(f"PHP {level}:" in output for level in ("Warning", "Notice", "Fatal error")):
        raise RuntimeError(f"{command} failed\n{output}")
    return completed.stdout


def locked(app):
    return {p["name"]: p for p in json.loads((app / "composer.lock").read_text())["packages"]}


def prepare_reference(app, packages, php, composer):
    # Restore the component manifests of the PHP checkout, keeping the same
    # local version mapping and the exact same application and vendor paths.
    native = locked(app)
    required = {"symfony/" + name for name in COMPONENTS}
    actual = {name for name, p in native.items() if "ext-symfony_rust" in p.get("require", {})}
    if "symfony/symfony" in native or actual != required:
        raise RuntimeError(f"Unexpected native package selection {sorted(actual)}")
    for name in required | {"symfony/framework-bundle", "symfony/twig-bundle", "symfony/doctrine-bridge"}:
        if native[name]["dist"]["type"] != "path":
            raise RuntimeError(f"{name} did not resolve to the local export.")
    for name, entry in native.items():
        if entry["dist"]["type"] != "path":
            continue
        metadata = json.loads((app / entry["dist"]["url"] / "composer.json").read_text())
        for key in ("name", "version", "require", "autoload"):
            if entry.get(key) != metadata.get(key):
                raise RuntimeError(f"Stale lock for {name} ({key}).")
    manifests = {}
    for path in (ROOT / "src/Symfony/Component").glob("*/composer.json"):
        package = json.loads(path.read_text())
        name = package["name"]
        if name not in required:
            continue
        manifest = packages / name.split("/")[1] / "composer.json"
        manifests[manifest] = manifest.read_bytes()
        metadata = json.loads(manifests[manifest])
        package["version"] = native[name]["version"]
        if metadata != dict(package, require={**package["require"], "ext-symfony_rust": "*"}):
            raise RuntimeError(f"Unexpected native metadata for {name}.")
        manifest.write_text(json.dumps(package, indent=4) + "\n")
    if len(manifests) != len(required):
        raise RuntimeError("Missing PHP component metadata.")
    run(app, [*php, composer, "update", *sorted(required), "--no-install", "--no-audit", *FLAGS], offline=True)
    reference = locked(app)
    if reference.keys() != native.keys():
        raise RuntimeError("The rollback changed the set of installed packages.")
    for name, entry in reference.items():
        if name not in required:
            if entry != native[name]:
                raise RuntimeError(f"The rollback changed {name}.")
        elif entry["version"] != native[name]["version"] or "ext-symfony_rust" in entry["require"]:
            raise RuntimeError(f"Unexpected rollback of {name}.")
    return {path: (path.read_bytes(), data) for path, data in manifests.items()}


def cache_state(app):
    cache = app / "var/cache/prod"
    root = cache / "App_KernelProdContainer.php"
    if not root.is_file():
        raise RuntimeError("Missing compiled application container.")
    files = [root, *cache.glob("Container*/**/*.php")]
    if len(files) < 2:
        raise RuntimeError("Missing compiled factories.")
    return {file: (file.stat().st_mtime_ns, hashlib.sha256(file.read_bytes()).digest()) for file in files}


def exercise(directory, php, composer, extension, preload):
    packages = directory / "components"
    run(ROOT, [sys.executable, "rust/tools/export-native.py", "--components", packages])
    app = directory / "app"
    shutil.copytree(RUNTIME, app, ignore=shutil.ignore_patterns("vendor", "var"))
    native = [*php, "-d", f"extension={extension}"]
    install = [composer, "install", "--prefer-dist", "--classmap-authoritative", *FLAGS]
    run(app, [*php, *install], missing="ext-symfony_rust")
    native_lock = (app / "composer.lock").read_bytes()
    manifests = prepare_reference(app, packages, php, composer)
    reference_lock = (app / "composer.lock").read_bytes()
    flags = ["-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if preload:
        flags += ["-d", f"opcache.preload={app / 'preload.php'}"]
    expected = None
    for mode, keep in [("rust", False), ("php", True), ("php", False), ("rust", True)]:
        backend = native if mode == "rust" else php
        if (app / "vendor").exists():
            shutil.rmtree(app / "vendor")
        for file, (php_manifest, native_manifest) in manifests.items():
            file.write_bytes(native_manifest if mode == "rust" else php_manifest)
        (app / "composer.lock").write_bytes(native_lock if mode == "rust" else reference_lock)
        run(app, [*backend, *install])
        run(app, [*backend, composer, "check-platform-reqs", "--no-plugins", "--no-scripts"])
        if mode == "rust":
            run(app, [*php, "-r", "require 'vendor/autoload.php';"], missing="symfony_rust")
            run(app, [*backend, "-d", "disable_functions=symfony_rust_required_members", "check.php", mode], missing="Missing native selection")
        if not keep and (app / "var").exists():
            shutil.rmtree(app / "var")
        saved = cache_state(app) if keep else None
        for index in range(2):
            output = run(app, [*backend, *flags, "check.php", mode, "preload" if preload else "normal"])
            if expected is None:
                expected = output
            if output != expected or len(output.splitlines()) != 10:
                raise RuntimeError(f"Unexpected storefront responses in {mode}, run {index}.")
            state = cache_state(app)
            if saved is not None and saved != state:
                raise RuntimeError(f"The container was rebuilt in {mode}.")
            saved = state
        print(f"MATCH: {mode}, {'reused' if keep else 'fresh'} container, 20 requests")
    print("PASS: FrameworkBundle, DoctrineBundle and TwigBundle with separate Symfony packages.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--composer", default="composer")
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--preload", action="store_true")
    args = parser.parse_args()
    composer = shutil.which(args.composer)
    if not composer:
        parser.error("Composer is required.")
    with tempfile.TemporaryDirectory(prefix="sf-bundle-install-") as tmp:
        exercise(Path(tmp), [args.php], str(Path(composer).resolve()), args.extension.resolve(strict=True), args.preload)
