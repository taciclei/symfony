#!/usr/bin/env python3
"""Install the exported package with Composer and compare the unchanged MVC storefront."""

import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
RUNTIME = ROOT / "rust/mvc-runtime"


def run(command, cwd, *, missing=None):
    env = dict(os.environ, COMPOSER_DISABLE_NETWORK="1")
    env.pop("SOURCE_DATE_EPOCH", None)
    result = subprocess.run(command, cwd=cwd, env=env, text=True, capture_output=True, timeout=120)
    output = result.stdout + result.stderr
    if missing is not None:
        if result.returncode == 0 or missing not in output:
            raise RuntimeError(f"Expected a failure mentioning {missing} from {command}\n{output}")
    elif result.returncode:
        raise RuntimeError(f"{command} failed\n{output}")
    return result.stdout


def packages(directory):
    lock = json.loads((directory / "composer.lock").read_text())
    return {entry["name"]: entry for entry in lock["packages"]}


def install(directory, php, native, composer):
    package = directory / "native"
    run([sys.executable, ROOT / "rust/tools/export-native.py", package], ROOT)
    expected = json.loads((ROOT / "composer.json").read_text())
    expected["require"]["ext-symfony_rust"] = "*"
    if json.loads((package / "composer.json").read_text()) != expected:
        raise RuntimeError("The exported package changed other Composer metadata.")

    app = directory / "rust/mvc-runtime"
    app.mkdir(parents=True)
    for name in ("shop.php", "preload.php", "composer.lock"):
        shutil.copyfile(RUNTIME / name, app / name)
    # Retain the original path repositories for Contracts and the PHP rollback.
    shutil.copyfile(ROOT / "composer.json", directory / "composer.json")
    (directory / "src").symlink_to(ROOT / "src", target_is_directory=True)
    project = json.loads((RUNTIME / "composer.json").read_text())
    for repository in project["repositories"]:
        if "symfony/symfony" in repository["options"]["versions"]:
            repository["url"] = "../../native"
            repository["options"]["symlink"] = False
    project["repositories"].append({"packagist.org": False})
    project["config"]["platform-check"] = True
    (app / "composer.json").write_text(json.dumps(project, indent=4) + "\n")

    flags = ["--no-interaction", "--no-plugins", "--no-scripts", "--no-progress"]
    update = [composer, "update", "symfony/symfony", "--no-install", "--no-audit", *flags]
    run([*php, *update], app, missing="ext-symfony_rust")
    run([*native, *update], app)
    locked = packages(app)
    original = packages(RUNTIME)
    fork = locked.pop("symfony/symfony")
    reference = original.pop("symfony/symfony")
    if locked != original or fork["version"] != reference["version"] or fork["require"] != expected["require"]:
        raise RuntimeError("Unexpected change to the locked dependencies.")
    command = [composer, "install", *flags]
    run([*php, *command], app, missing="ext-symfony_rust")
    run([*native, *command], app)
    run([*native, composer, "check-platform-reqs", "--no-plugins", "--no-scripts"], app)
    run([*php, "-r", "require 'vendor/autoload.php';"], app, missing="symfony_rust")
    installed = app / "vendor/symfony/symfony"
    if installed.is_symlink() or (installed / "composer.json").read_bytes() != (package / "composer.json").read_bytes():
        raise RuntimeError("Composer did not install the exported package.")
    run([*native, "-r", r"""
        require 'vendor/autoload.php';
        $builder = new Symfony\Component\DependencyInjection\ContainerBuilder();
        $source = (new ReflectionClass($builder))->getFileName();
        if (!str_starts_with($source, realpath('vendor/symfony/symfony').DIRECTORY_SEPARATOR)) {
            throw new LogicException('The installed package was bypassed.');
        }
        $private = $builder->register('unused');
        if (!function_exists('symfony_rust_no_preload') || [$private] !== symfony_rust_no_preload($builder)) {
            throw new LogicException('Missing native preload selection.');
        }
    """], app)
    print(f"PASS: Composer requires ext-symfony_rust. All {len(locked)} other locked packages are unchanged.")
    return app


def rollback(app, php, composer):
    # Restore from the original lock into a fresh vendor directory. The original
    # path repository points to an ancestor of this installation.
    (app / "vendor").rename(app / "native-vendor")
    for name in ("composer.json", "composer.lock"):
        shutil.copyfile(RUNTIME / name, app / name)
    run([*php, composer, "install", "--no-interaction", "--no-plugins", "--no-scripts", "--no-progress"], app)
    if (app / "vendor/symfony/symfony").resolve() != app.parents[1].resolve():
        raise RuntimeError("Composer did not restore the local PHP package.")


def storefront(path, base, mode, cache, preload):
    cache.mkdir()
    command = [*base, "-d", "opcache.enable_cli=1", "-d", "opcache.revalidate_freq=0"]
    if preload:
        command += ["-d", f"opcache.preload={path / 'preload.php'}"]
    results = []
    for phase in ("cold", "warm", "change", "reuse"):
        output = run([*command, "shop.php", mode, cache, phase, "preload" if preload else "normal"], path)
        results.append(json.loads(output))
    return results


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--composer", default="composer")
    parser.add_argument("--extension", type=Path, required=True)
    parser.add_argument("--preload", action="store_true")
    args = parser.parse_args()
    php = [args.php]
    native = [*php, "-d", f"extension={args.extension.resolve(strict=True)}"]
    composer = shutil.which(args.composer)
    if not composer:
        parser.error("Composer is required.")

    with tempfile.TemporaryDirectory(prefix="sf-native-install-") as temp:
        directory = Path(temp)
        composer = str(Path(composer).resolve())
        app = install(directory, php, native, composer)
        reference = storefront(RUNTIME, php, "php", directory / "reference", args.preload)
        if reference != storefront(app, native, "rust", directory / "installed", args.preload):
            raise RuntimeError("Installed storefront differs from the PHP reference.")
        rollback(app, php, composer)
        if reference != storefront(app, php, "php", directory / "restored", args.preload):
            raise RuntimeError("Storefront differs from the PHP reference after rollback.")
        print("MATCH: controller responses, Doctrine state and Twig output across four phases before and after rollback")


if __name__ == "__main__":
    main()
