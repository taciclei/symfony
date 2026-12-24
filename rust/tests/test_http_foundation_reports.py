import importlib.util
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('http_foundation_gate', Path(__file__).resolve().parents[1] / 'tools/test-http-foundation.py')
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


class HttpFoundationReportTest(unittest.TestCase):
    def report(self, xml, skips=(), class_skips=()):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory, 'report.xml')
            path.write_text(xml)
            return gate.read_results(path, set(skips), set(class_skips))

    def test_rejects_empty_report(self):
        with self.assertRaisesRegex(RuntimeError, 'empty'):
            self.report('<testsuites/>')

    def test_class_skips_are_counted_and_must_be_declared(self):
        xml = '<testsuites><testsuite tests="18" assertions="1" skipped="17" errors="0" failures="0"><testsuite name="Optional" tests="17" assertions="0" skipped="17" errors="0" failures="0"/><testcase classname="Bag" name="testGet" assertions="1"/></testsuite></testsuites>'
        with self.assertRaisesRegex(RuntimeError, 'Class skip inventory'):
            self.report(xml)
        result = self.report(xml, class_skips=[('Optional', 17)])
        self.assertEqual((18, 1, 17), result[0])
        self.assertEqual([('Optional', 17)], result[2])

    def test_rejects_a_truncated_report(self):
        xml = '<testsuites><testsuite tests="2" assertions="1" skipped="0" errors="0" failures="0"><testcase classname="Bag" name="testGet" assertions="1"/></testsuite></testsuites>'
        with self.assertRaisesRegex(RuntimeError, 'Totals'):
            self.report(xml)

    def test_rejects_new_or_missing_skips(self):
        xml = '<testsuites><testsuite tests="1" assertions="0" skipped="1" errors="0" failures="0"><testcase classname="Bag" name="testGet" assertions="0"><skipped/></testcase></testsuite></testsuites>'
        with self.assertRaisesRegex(RuntimeError, 'Test skip inventory'):
            self.report(xml)
        with self.assertRaisesRegex(RuntimeError, 'Test skip inventory'):
            self.report(xml, skips=[('Bag', 'other')])
        self.assertEqual((1, 0, 1), self.report(xml, skips=[('Bag', 'testGet')])[0])

    def test_rejects_test_failures(self):
        for outcome in ('failure', 'error'):
            xml = f'<testsuites><testsuite tests="1" assertions="1" skipped="0" errors="0" failures="0"><testcase classname="Bag" name="testGet" assertions="1"><{outcome}/></testcase></testsuite></testsuites>'
            with self.subTest(outcome=outcome), self.assertRaisesRegex(RuntimeError, 'failed'):
                self.report(xml)

    def test_rejects_duplicate_identities(self):
        case = '<testcase classname="Bag" name="testGet" assertions="1"/>'
        xml = f'<testsuites><testsuite tests="2" assertions="2" skipped="0" errors="0" failures="0">{case}{case}</testsuite></testsuites>'
        with self.assertRaisesRegex(RuntimeError, 'Duplicate'):
            self.report(xml)
