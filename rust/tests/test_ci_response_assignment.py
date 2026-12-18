import unittest

import test_ci_responses


class ResponseStatusCoverageTest(unittest.TestCase):
    def test_jit_and_phpunit_run_before_and_after_preload(self):
        harness = test_ci_responses.HttpChecksTest()
        for backend in ("php", "rust"):
            with self.subTest(backend=backend):
                result, calls, _ = harness.run_checks(backend)
                self.assertEqual(0, result.returncode, result.stderr)
                jit = [c for c in calls if "rust/integration/response-assignment.php" in c]
                unit = [c for c in calls if "rust/tests/ResponseAssignmentTest.php" in c]
                for group in (jit, unit):
                    self.assertEqual(2, len(group))
                    self.assertNotIn("opcache.preload=", group[0])
                    self.assertIn("opcache.preload=", group[1])
                for call in jit:
                    self.assertIn("opcache.jit=tracing", call)
                    self.assertTrue(call.endswith(f"response-assignment.php {backend}"))
                for call in unit:
                    self.assertIn("--fail-on-skipped", call)
                    self.assertIn("--fail-on-empty-test-suite", call)
