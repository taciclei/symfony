"""Offline checks for measurements published with the Symfony Rust port."""

import json
from pathlib import Path
import runpy
import unittest


RUST = Path(__file__).resolve().parents[1]
PERF = runpy.run_path(str(RUST / "tools/report-performance.py"))


class PerformanceReportTest(unittest.TestCase):
    def test_report_matches_every_recorded_sample(self):
        records = {path.stem: json.loads(path.read_text()) for path in (RUST / "performance").glob("*.json")}
        self.assertEqual(set(PERF["SUITES"]), set(records))
        self.assertEqual((RUST / "PERFORMANCE.md").read_text(), PERF["render"](records))

    def test_median_time_saved_and_faster_pairs_are_distinct(self):
        result = PERF["summarize"]("case", {"php": [10, 20, 100], "rust": [15, 20, 5]})
        self.assertEqual((20, 15, 25, 1), (result.php, result.rust, result.saved, result.wins))
        self.assertEqual(-50, PERF["summarize"]("slower", {"php": [10], "rust": [15]}).saved)

    def test_unpaired_or_invalid_samples_cannot_replace_a_report(self):
        name = "event-dispatcher"
        spec = PERF["SUITES"][name]
        for bad in (None, 0, -1, float("inf"), float("nan"), True, "10"):
            with self.subTest(value=bad):
                rows = {key: [{"case": 10}] * spec.rounds for key in ("php", "rust")}
                rows["rust"][0] = {} if bad is None else {"case": bad}
                raw = {"reference": PERF["BASELINE"], "iterations": spec.iterations, "samples": rows}
                with self.assertRaises(ValueError):
                    PERF["record"](name, raw, "a" * 40, "PHP", "2026-12-23")

    def test_mismatched_reference_or_preload_is_rejected(self):
        name = "compile-finalization-preload"
        spec = PERF["SUITES"][name]
        samples = {m: [{"case": 1}] * spec.rounds for m in ("php", "rust")}
        raw = {"reference": PERF["BASELINE"], "iterations": spec.iterations, "samples": samples}
        with self.assertRaises(ValueError):
            PERF["record"](name, raw, "a" * 40, "PHP", "2026-12-23")
        raw.update(preload_compiler=True, reference="f" * 40)
        with self.assertRaises(ValueError):
            PERF["record"](name, raw, "a" * 40, "PHP", "2026-12-23")


if __name__ == "__main__":
    unittest.main()
