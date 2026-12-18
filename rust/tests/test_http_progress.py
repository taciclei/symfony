from contextlib import redirect_stdout
import importlib.util
from io import StringIO
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch


spec = importlib.util.spec_from_file_location("http", Path(__file__).parents[1] / "tools/test-http-foundation.py")
http = importlib.util.module_from_spec(spec)
spec.loader.exec_module(http)


class HttpProgressTest(unittest.TestCase):
    def test_parallel_start_is_visible_before_phpunit_finishes_and_failure_keeps_its_code(self):
        log = StringIO()

        def run(command, **kwargs):
            self.assertEqual("Starting php, upstream\n", log.getvalue())
            self.assertIn("--do-not-record-test-run-history", command)
            return subprocess.CompletedProcess(command, 42, stdout=b"failed test\n")

        with redirect_stdout(log), patch.object(http.subprocess, "run", side_effect=run):
            with self.assertRaises(subprocess.CalledProcessError) as error:
                http.run_phpunit(["php", "phpunit"], Path.cwd(), {}, "php, upstream", True)
        self.assertEqual(42, error.exception.returncode)
        self.assertIn("exit 42", log.getvalue())
        self.assertIn("failed test", log.getvalue())

    def test_summary_counts_each_matching_suite_once(self):
        with tempfile.TemporaryDirectory() as temp:
            report = Path(temp) / "summary"
            with patch.dict(http.os.environ, {"GITHUB_STEP_SUMMARY": str(report)}):
                http.report_comparison({"upstream": ((1000, 1200, 4), [], []), "headers": ((10, 28, 0), [], [])})
            self.assertIn("2 suites matched across 1,010 tests, 1,228 assertions and 4 expected skips per backend.", report.read_text())
