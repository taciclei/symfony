#!/usr/bin/env python3
"""Export the committed Symfony PHP package for use with the native extension."""

import argparse
import json
from pathlib import Path
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[2]


# The local path repository must identify untagged packages without
# relying on the consuming application's VCS branch.
NATIVE_COMPONENTS = {
    "symfony/config",
    "symfony/dependency-injection",
    "symfony/event-dispatcher",
    "symfony/http-foundation",
    "symfony/http-kernel",
    "symfony/routing",
}


def unpack(revision, paths, destination, archive):
    destination.mkdir()
    subprocess.run([
        "git", "archive", "--format=tar", f"--output={archive}", revision, *paths,
    ], cwd=ROOT, check=True)
    subprocess.run(["tar", "-xf", archive, "-C", destination], check=True)


def components(source, revision, archive):
    # The root archive excludes Contracts. Use its own tree and archive rules.
    symfony = source / "src/Symfony"
    unpack(f"{revision}:src/Symfony/Contracts", [], symfony / "Contracts", archive)
    result = source.parent / "components"
    result.mkdir()
    found = set()
    for path in ("Component", "Component/Security", "Bridge", "Bundle", "Contracts"):
        for manifest in sorted((symfony / path).glob("*/composer.json")):
            package = json.loads(manifest.read_text())
            vendor, name = package["name"].split("/")
            if vendor != "symfony" or not name or name in (".", "..") or name in found:
                raise RuntimeError(f"Unexpected component {package['name']}")
            found.add(name)
            package["version"] = "3.9.x-dev" if path == "Contracts" else "8.3.x-dev"
            if package["name"] in NATIVE_COMPONENTS:
                package["require"]["ext-symfony_rust"] = "*"
            manifest.write_text(json.dumps(package, ensure_ascii=False, indent=4) + "\n")
            manifest.parent.rename(result / name)
    missing = NATIVE_COMPONENTS - {"symfony/" + name for name in found}
    if missing:
        raise RuntimeError(f"Missing native components {sorted(missing)}")
    return result


def export(destination, *, split=False):
    destination = destination.absolute()
    if destination.exists() or destination.is_symlink():
        raise FileExistsError(destination)

    revision = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    with tempfile.TemporaryDirectory(dir=destination.parent, prefix=".native-") as staging:
        package = Path(staging) / "symfony"
        archive = Path(staging) / "package.tar"
        unpack(revision, ["composer.json", "LICENSE", "README.md", "src"], package, archive)
        manifest = package / "composer.json"
        metadata = json.loads(manifest.read_text())
        if metadata["name"] != "symfony/symfony":
            raise RuntimeError("Expected the Symfony monorepo package.")
        if split:
            package = components(package, revision, archive)
        else:
            metadata["require"]["ext-symfony_rust"] = "*"
            manifest.write_text(json.dumps(metadata, ensure_ascii=False, indent=4) + "\n")
        package.rename(destination)
    label = "Symfony components" if split else "symfony/symfony"
    print(f"Exported {label} at {revision} to {destination}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--components", action="store_true", help="Export separate path packages for FrameworkBundle applications")
    parser.add_argument("destination", type=Path, help="New directory for the Composer path repository")
    args = parser.parse_args()
    export(args.destination, split=args.components)
