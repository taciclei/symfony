#!/usr/bin/env python3

import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
import xml.etree.ElementTree as ET


def run(command, root):
    result = subprocess.run(command, cwd=root)
    if result.returncode:
        raise RuntimeError("Command failed with exit code " + str(result.returncode))


def read_results(path):
    cases = ET.parse(path).getroot().findall(".//testcase")
    if not cases:
        raise RuntimeError("No tests executed in " + str(path))
    for case in cases:
        if any(case.find(tag) is not None for tag in ("failure", "error", "skipped")):
            raise RuntimeError("A test failed, errored or was skipped: " + case.attrib["name"])
    return sorted((case.attrib.get("class", case.attrib.get("classname", "")), case.attrib["name"], case.attrib.get("assertions", "")) for case in cases)


def main():
    parser = argparse.ArgumentParser(description="Run the complete unchanged EventDispatcher suite with PHP and Rust.")
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", required=True, type=Path)
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[2]
    extension = args.extension.resolve(strict=True)
    os.environ['SYMFONY_RUST_TEST_EXTENSION'] = str(extension)
    reports = root / "rust/reports"
    reports.mkdir(exist_ok=True)
    guard = [sys.executable, str(root / "rust/tools/check-tests.py")]
    run(guard, root)
    results = {}
    for mode in ("php", "rust"):
        php = [args.php]
        if mode == "rust":
            php.extend(["-d", "extension=" + str(extension)])
        probe = subprocess.run(php + ["-r", "echo json_encode(['php' => PHP_VERSION, 'native' => extension_loaded('symfony_rust')]);"], cwd=root, check=True, capture_output=True, text=True)
        environment = json.loads(probe.stdout)
        if environment["native"] != (mode == "rust"):
            raise RuntimeError("The requested backend is not active: " + mode)
        print(f"Backend: {mode}; PHP: {environment['php']}", flush=True)
        phpunit = php + [str(root / "rust/test-runtime/vendor/bin/phpunit")]
        for suite in ("upstream", "boundary"):
            report = reports / (mode + "-" + suite + ".xml")
            report.unlink(missing_ok=True)
            command = phpunit + ["--bootstrap", str(root / "rust/test-runtime/vendor/autoload.php"), "--cache-directory", str(root / "rust/.phpunit.cache"), "--colors=never", "--fail-on-empty-test-suite", "--fail-on-warning", "--fail-on-risky", "--fail-on-deprecation", "--fail-on-phpunit-deprecation", "--log-junit", str(report)]
            if suite == "upstream":
                command += ["--configuration", str(root / "src/Symfony/Component/EventDispatcher/phpunit.xml.dist")]
            else:
                command += ["--no-configuration", str(root / "rust/tests")]
            run(command, root)
            results[mode, suite] = read_results(report)
        run(guard, root)
    for suite in ("upstream", "boundary"):
        if results["php", suite] != results["rust", suite]:
            raise RuntimeError("Test identities or assertion counts differ: " + suite)
        print(f"MATCH: {len(results['php', suite])} {suite} test cases; identical names and assertion counts.")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, RuntimeError, ET.ParseError, subprocess.CalledProcessError) as error:
        print("Validation failed: " + str(error), file=sys.stderr)
        sys.exit(1)
