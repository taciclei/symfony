#!/usr/bin/env python3

import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET


# These skips are in the pinned upstream suite, not introduced by the native runner.
DI_SKIPS = {
    ("Symfony\\Component\\DependencyInjection\\Tests\\Compiler\\IntegrationTest", name)
    for name in ("testNestedLocatorConfiguredViaAttribute", "testSubscribedServiceWithAutowireLocatorAttribute")
} | {
    ("Symfony\\Component\\DependencyInjection\\Tests\\Loader\\IniFileLoaderTest", f"testTypeConversionsWithNativePhp with data set #{index}")
    for index in (12, 15, 19, 21, 22, 23, 24, 25)
}


def read_results(path, expected_skips):
    cases = ET.parse(path).getroot().findall(".//testcase")
    if not cases:
        raise RuntimeError("No integration tests executed: " + str(path))
    result, skipped = [], set()
    for case in cases:
        identity = (case.attrib.get("class", case.attrib.get("classname", "")), case.attrib["name"])
        if case.find("failure") is not None or case.find("error") is not None:
            raise RuntimeError("Integration test failed: " + repr(identity))
        is_skipped = case.find("skipped") is not None
        if is_skipped:
            skipped.add(identity)
        result.append((*identity, case.attrib.get("assertions", ""), is_skipped))
    if skipped != expected_skips:
        raise RuntimeError(f"Upstream skip inventory changed: extra={skipped - expected_skips!r}; missing={expected_skips - skipped!r}")
    return sorted(result)


def main():
    parser = argparse.ArgumentParser(description="Compare complete unchanged DI and HttpKernel suites and additional lifecycle tests.")
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", required=True, type=Path)
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[2]
    extension = args.extension.resolve(strict=True)
    reports = root / "rust/reports"
    reports.mkdir(exist_ok=True)
    guard = [sys.executable, "rust/tools/check-tests.py"]
    subprocess.run(guard, cwd=root, check=True)
    with tempfile.TemporaryDirectory(prefix="sf-native-ini-") as directory:
        Path(directory, "99-symfony-rust.ini").write_text('extension="' + str(extension) + '"\n')
        for component in ("DependencyInjection", "HttpKernel", "lifecycle"):
            results = {}
            for native in (False, True):
                mode = "rust" if native else "php"
                env = dict(os.environ)
                if native:
                    env["PHP_INI_SCAN_DIR"] = env.get("PHP_INI_SCAN_DIR", "") + os.pathsep + directory
                probe = subprocess.check_output([args.php, "-r", "echo json_encode(extension_loaded('symfony_rust'));"], cwd=root, env=env, text=True)
                if json.loads(probe) != native:
                    raise RuntimeError("The requested integration backend is not active: " + mode)
                report = reports / f"{mode}-integration-{component}.xml"
                report.unlink(missing_ok=True)
                command = [args.php, str(root / "vendor/bin/phpunit"), "--bootstrap", str(root / "vendor/autoload.php"), "--colors=never", "--fail-on-empty-test-suite", "--fail-on-warning", "--fail-on-risky", "--fail-on-deprecation", "--fail-on-phpunit-deprecation", "--log-junit", str(report)]
                if component == "lifecycle":
                    command += ["--no-configuration", str(root / "rust/integration-tests")]
                else:
                    command += ["--configuration", str(root / f"src/Symfony/Component/{component}/phpunit.xml.dist")]
                print(f"Integration suite: {component}; backend: {mode}", flush=True)
                subprocess.run(command, cwd=root, env=env, check=True)
                results[mode] = read_results(report, DI_SKIPS if component == "DependencyInjection" else set())
            if results["php"] != results["rust"]:
                raise RuntimeError("Integration test identities, assertion counts or skip states differ: " + component)
            print(f"MATCH: {component}: {len(results['php'])} cases, {sum(int(row[2]) for row in results['php'])} assertions, {sum(row[3] for row in results['php'])} unchanged upstream skips", flush=True)
    subprocess.run(guard, cwd=root, check=True)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, RuntimeError, ET.ParseError, subprocess.SubprocessError) as error:
        print("Integration validation failed: " + str(error), file=sys.stderr)
        sys.exit(1)
