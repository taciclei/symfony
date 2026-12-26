"""An installed extension must stay compatible with later PHP code."""

import copy
from pathlib import Path
import runpy
import subprocess
import sys
import unittest


TOOL = Path(__file__).resolve().parents[1] / "tools/check-abi.py"
ABI = runpy.run_path(str(TOOL))


class ExtensionAbiTest(unittest.TestCase):
    def test_functions_match_the_marker(self):
        result = subprocess.run([sys.executable, str(TOOL)], capture_output=True, text=True)
        self.assertEqual(0, result.returncode, result.stderr)

    def test_each_function_of_the_stub_is_read(self):
        stub = (TOOL.parents[1] / "stubs/symfony_rust.php").read_text()
        self.assertEqual(stub.count("\nfunction symfony_rust_"), len(ABI["read"]()["functions"]))

    def test_incompatible_changes_are_found(self):
        record = {"marker": "A", "functions": {"symfony_rust_a": "(int $a): int", "symfony_rust_b": "(): int"}}
        current = copy.deepcopy(record)
        self.assertEqual([], ABI["problems"](record, current, {}))
        current["functions"]["symfony_rust_a"] = "(int $a, int $b): int"
        del current["functions"]["symfony_rust_b"]
        self.assertEqual(2, len(ABI["problems"](record, current, {})))
        self.assertEqual(1, len(ABI["problems"](record, {**current, "marker": "B"}, {})))

    def test_a_new_function_needs_a_check(self):
        record = {"marker": "A", "functions": {}}
        current = {"marker": "A", "functions": {"symfony_rust_a": "(): int"}}
        self.assertEqual(1, len(ABI["problems"](record, current, {"a.php": "symfony_rust_a();"})))
        guarded = r"if (\function_exists('symfony_rust_a')) { symfony_rust_a(); }"
        self.assertEqual([], ABI["problems"](record, current, {"a.php": guarded}))


if __name__ == "__main__":
    unittest.main()
