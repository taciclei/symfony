import importlib.util
from pathlib import Path
import tempfile
import unittest


spec = importlib.util.spec_from_file_location("integration_gate", Path(__file__).resolve().parents[1] / "tools/test-event-dispatcher-integrations.py")
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


class IntegrationReportTest(unittest.TestCase):
    def report(self, xml, skipped=None):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory, "results.xml")
            path.write_text(xml)
            return gate.read_results(path, skipped or set())

    def test_rejects_empty_suite(self):
        with self.assertRaisesRegex(RuntimeError, "No integration tests"):
            self.report("<testsuites/>")

    def test_rejects_test_errors_and_failures(self):
        for outcome in ("error", "failure"):
            with self.subTest(outcome=outcome), self.assertRaisesRegex(RuntimeError, "Integration test failed"):
                self.report(f'<testsuite><testcase classname="Fixture" name="testCase"><{outcome}/></testcase></testsuite>')

    def test_rejects_new_skips(self):
        with self.assertRaisesRegex(RuntimeError, "skip inventory changed"):
            self.report('<testsuite><testcase classname="Fixture" name="testCase"><skipped/></testcase></testsuite>')

    def test_rejects_missing_known_skips(self):
        with self.assertRaisesRegex(RuntimeError, "skip inventory changed"):
            self.report('<testsuite><testcase classname="Fixture" name="testCase" assertions="1"/></testsuite>', {("Fixture", "upstreamSkip")})

    def test_keeps_assertion_counts_and_upstream_skip_states(self):
        result = self.report('<testsuite><testcase classname="Fixture" name="testCase" assertions="4"/><testcase classname="Fixture" name="upstreamSkip" assertions="0"><skipped/></testcase></testsuite>', {("Fixture", "upstreamSkip")})
        self.assertEqual([("Fixture", "testCase", "4", False), ("Fixture", "upstreamSkip", "0", True)], result)
