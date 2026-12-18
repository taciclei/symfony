import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


SCRIPT = Path(__file__).parents[1] / "tools/test-rust.py"
REPORT = "test result: ok. 11 passed; 0 failed; 0 ignored; 0 measured; 0 filtered out; finished in 0.00s"


class RustUnitGateTest(unittest.TestCase):
    def run_gate(self, report, *, status=0):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            cargo = directory / "cargo"
            cargo.write_text("""#!/bin/sh
echo "compiler diagnostic" >&2
echo "test output"
echo "$REPORT"
exit "$STATUS"
""")
            cargo.chmod(0o755)
            summary = directory / "summary"
            summary.write_text("Earlier step\n")
            env = dict(os.environ, PATH=tmp + os.pathsep + os.environ["PATH"],
                       REPORT=report, STATUS=str(status), GITHUB_STEP_SUMMARY=str(summary))
            result = subprocess.run(
                [sys.executable, SCRIPT],
                env=env, text=True, capture_output=True,
            )
            self.assertIn("cargo test --manifest-path rust/Cargo.toml --locked --lib -- --color never", result.stdout)
            self.assertIn("compiler diagnostic", result.stderr)
            self.assertIn("test output", result.stdout)
            return result, summary.read_text()

    def test_only_publish_a_successful_count(self):
        result, summary = self.run_gate(REPORT)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("Earlier step\n### Rust unit tests\n\n11 passed, none ignored or filtered.\n", summary)

    def test_fail_if_cargo_fails_after_successful_output(self):
        result, summary = self.run_gate(REPORT, status=101)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("101", result.stderr)
        self.assertEqual("Earlier step\n", summary)

    def test_reject_incomplete_or_missing_results(self):
        for report in ("", REPORT.replace("11 passed", "0 passed"),
                       REPORT.replace("0 ignored", "1 ignored"), REPORT.replace("0 filtered", "1 filtered")):
            with self.subTest(report=report):
                result, summary = self.run_gate(report)
                self.assertNotEqual(0, result.returncode)
                self.assertIn("incomplete Rust unit test results", result.stderr)
                self.assertEqual("Earlier step\n", summary)
