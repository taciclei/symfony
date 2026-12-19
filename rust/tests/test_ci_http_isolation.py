from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import unittest

import test_ci_responses


class HttpIsolationTest(unittest.TestCase):
    def test_parallel_runs_have_separate_fixture_paths_and_clean_up(self):
        def run(backend):
            return test_ci_responses.HttpChecksTest().run_checks(backend)

        with ThreadPoolExecutor(max_workers=2) as pool:
            runs = list(pool.map(run, ("php", "rust")))

        directories = set()
        for result, calls, report in runs:
            self.assertEqual(0, result.returncode, result.stderr)
            directory = calls[0].split("sys_temp_dir=", 1)[1].split(" ", 1)[0]
            self.assertTrue(directory)
            self.assertNotIn(directory, directories)
            directories.add(directory)
            self.assertFalse(Path(directory).exists())
            self.assertTrue(all(f"sys_temp_dir={directory}" in call.split() for call in calls))
            for file in ("Tests/UriSignerTest.php", "rust/tests/UriCanonicalTest.php", "rust/tests/UriSignerBoundaryTest.php"):
                suites = [call for call in calls if file in call]
                self.assertEqual(2, len(suites))
                self.assertNotIn("opcache.preload=", suites[0])
                self.assertIn("opcache.preload=", suites[1])
            for mode in ("before", "with"):
                self.assertIn(f"| URI signer boundaries {mode} preload | OK (123 tests, 456 assertions) |", report)

    def test_failure_removes_the_directory_without_changing_the_exit_code(self):
        result, calls, _ = test_ci_responses.HttpChecksTest().run_checks("rust", fail_at=1, summary=False)
        self.assertEqual(42, result.returncode)
        directory = calls[0].split("sys_temp_dir=", 1)[1].split(" ", 1)[0]
        self.assertTrue(directory)
        self.assertFalse(Path(directory).exists())
