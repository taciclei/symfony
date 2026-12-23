"""Keep the public-call comparison complete for all three runtimes."""

import json
from pathlib import Path
import runpy
import unittest


RUST = Path(__file__).resolve().parents[1]
REPORT = runpy.run_path(str(RUST / "tools/report-performance.py"))
GROUPS = runpy.run_path(str(RUST / "tools/benchmark-component-calls.py"))["GROUPS"]


class ComponentCallsTest(unittest.TestCase):
    def test_published_calls_include_the_unextended_branch(self):
        for group, (component, cases) in GROUPS.items():
            name = group + "-calls"
            data = json.loads((RUST / "performance" / (name + ".json")).read_text())
            self.assertEqual(component, REPORT["SUITES"][name].component)
            self.assertEqual(cases, list(data["samples_ns"]))
            REPORT["validate"](name, data)
            data["samples_ns"][cases[0]]["fallback"].pop()
            with self.assertRaises(ValueError):
                REPORT["validate"](name, data)

    def test_missing_branch_cannot_be_reported_as_a_native_gain(self):
        name = "foundation-calls"
        spec = REPORT["SUITES"][name]
        samples = {mode: [{"a": 10}] * spec.rounds for mode in ("php", "rust")}
        raw = {"reference": REPORT["BASELINE"], "iterations": spec.iterations, "samples": samples}
        with self.assertRaises(ValueError):
            REPORT["record"](name, raw, "a" * 40, "PHP", "2026-12-23")


if __name__ == "__main__":
    unittest.main()
