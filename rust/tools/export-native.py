#!/usr/bin/env python3
"""Export the committed Symfony PHP package for use with the native extension."""

import argparse
import json
from pathlib import Path
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[2]


def export(destination):
    destination = destination.absolute()
    if destination.exists() or destination.is_symlink():
        raise FileExistsError(destination)

    revision = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    with tempfile.TemporaryDirectory(dir=destination.parent, prefix=".native-") as staging:
        package = Path(staging) / "symfony"
        package.mkdir()
        archive = Path(staging) / "package.tar"
        subprocess.run([
            "git", "archive", "--format=tar", f"--output={archive}", revision,
            "composer.json", "LICENSE", "README.md", "src",
        ], cwd=ROOT, check=True)
        subprocess.run(["tar", "-xf", archive, "-C", package], check=True)
        manifest = package / "composer.json"
        metadata = json.loads(manifest.read_text())
        if metadata["name"] != "symfony/symfony":
            raise RuntimeError("Expected the Symfony monorepo package.")
        metadata["require"]["ext-symfony_rust"] = "*"
        manifest.write_text(json.dumps(metadata, ensure_ascii=False, indent=4) + "\n")
        package.rename(destination)
    print(f"Exported symfony/symfony at {revision} to {destination}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("destination", type=Path, help="New directory for the Composer path repository")
    export(parser.parse_args().destination)
