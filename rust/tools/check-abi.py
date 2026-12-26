#!/usr/bin/env python3
"""Keep the functions of the extension compatible with the PHP code under one marker.

PHP selects the extension by its marker alone. A changed function would break
an application that still loads the previous binary, so it needs a new marker.
A new function needs a function_exists() check where PHP calls it.
"""

import argparse
import json
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[2]
RECORD = ROOT / "rust/abi.json"
FUNCTION = re.compile(r"^function (symfony_rust_\w+)(\(.*)$", re.MULTILINE)


def read(root=ROOT):
    marker = re.search(r'"(SYMFONY_RUST_ABI_\d+)"', (root / "rust/src/runtime.rs").read_text())[1]
    stubs = (root / "rust/stubs/symfony_rust.php").read_text()
    return {"marker": marker, "functions": dict(sorted(FUNCTION.findall(stubs)))}


def problems(record, current, sources):
    """Sources maps each PHP file to its content."""
    if record["marker"] != current["marker"]:
        return ["The marker changed: record the new functions with --update."]
    found = []
    for name, signature in record["functions"].items():
        if name not in current["functions"]:
            found.append(f"{name}() was removed.")
        elif current["functions"][name] != signature:
            found.append(f"{name}() changed its signature.")
    added = current["functions"].keys() - record["functions"].keys()
    for path, content in sources.items():
        for name in sorted(added & set(re.findall(r"symfony_rust_\w+", content))):
            if not re.search(rf"function_exists\(['\"]{name}['\"]\)", content):
                found.append(f"{path} calls {name}() without function_exists().")
    return found


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--update", action="store_true", help="Record the functions of a new marker.")
    args = parser.parse_args()
    current = read()
    if args.update:
        if RECORD.exists() and json.loads(RECORD.read_text())["marker"] == current["marker"]:
            raise SystemExit(f"{current['marker']} is already recorded. Choose a new marker first.")
        RECORD.write_text(json.dumps(current, indent=1) + "\n")
        return
    sources = {str(path.relative_to(ROOT)): path.read_text(errors="replace")
               for path in (ROOT / "src/Symfony").rglob("*.php") if "Tests" not in path.parts}
    if not any(current["marker"] in content for content in sources.values()):
        raise SystemExit("The PHP code of Symfony is missing.")
    if found := problems(json.loads(RECORD.read_text()), current, sources):
        raise SystemExit("\n".join(found))
    print(f"{current['marker']}: {len(current['functions'])} functions are compatible.")


if __name__ == "__main__":
    main()
