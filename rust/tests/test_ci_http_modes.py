import unittest

import test_ci_responses


class HttpPreloadCoverageTest(unittest.TestCase):
    def test_same_http_suite_runs_in_both_modes_on_both_backends(self):
        harness = test_ci_responses.HttpChecksTest()
        suites = []
        for backend in ("php", "rust"):
            with self.subTest(backend=backend):
                result, calls, report = harness.run_checks(backend)
                self.assertEqual(0, result.returncode, result.stderr)
                http = [c for c in calls if "vendor/bin/phpunit --configuration " in c]
                self.assertEqual(2, len(http))
                before, after = http
                self.assertNotIn("opcache.preload=", before)
                self.assertIn("opcache.preload=", after)
                suite = before.split("vendor/bin/phpunit ", 1)[1]
                self.assertEqual(suite, after.split("vendor/bin/phpunit ", 1)[1])
                self.assertIn("/Tests/*BagTest.php", suite)
                self.assertIn("/Tests/RequestMatcher", suite)
                self.assertIn("rust/tests/CacheControlMethodsTest.php", suite)
                self.assertIn("--fail-on-skipped", suite)
                suites.append(suite)
                for mode in ("before", "with"):
                    label = f"PHPUnit {mode} preload"
                    self.assertIn(f"Running {label} ({backend})", result.stdout)
                    self.assertIn(f"| {label} | OK (123 tests, 456 assertions) |", report)
        self.assertEqual(2, len(suites))
        self.assertEqual(suites[0], suites[1])
