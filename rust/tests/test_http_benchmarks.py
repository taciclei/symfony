from contextlib import redirect_stdout
import importlib.util
import io
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('benchmarks', Path(__file__).resolve().parents[1] / 'tools/benchmark-http-foundation.py')
benchmarks = importlib.util.module_from_spec(spec)
spec.loader.exec_module(benchmarks)


class HttpBenchmarkTest(unittest.TestCase):
    def collect(self, sample, previous=None, script='test.php'):
        with patch.object(benchmarks, 'sample', return_value=sample):
            return benchmarks.collect(None, 'php', None, [(script, 1)], previous)

    def test_rejects_duplicate_json_keys(self):
        with self.assertRaisesRegex(ValueError, 'Duplicate'):
            json.loads('{"case": 1, "case": 2}', object_pairs_hook=benchmarks.unique_cases)

    def test_rejects_incomplete_groups_and_overlaps(self):
        with self.assertRaisesRegex(ValueError, 'Missing'):
            self.collect({})
        with patch.object(benchmarks, 'sample', return_value={'case': 1}):
            with self.assertRaisesRegex(ValueError, 'duplicate'):
                benchmarks.collect(None, 'php', None, [('one.php', 1), ('two.php', 1)], None)

    def test_rejects_invalid_timings(self):
        for value in [False, True, 0, -1, float('nan'), float('inf'), '1', None]:
            with self.subTest(value=value), self.assertRaisesRegex(ValueError, 'Invalid timing'):
                self.collect({'case': value})

    def test_creation_must_return_identical_values_across_backends_and_rounds(self):
        timings = {'create': 1.5}
        result = {'create': ['GET', '/a']}
        self.assertEqual((timings, result), self.collect([timings, result], script='request-creation.php'))
        with self.assertRaisesRegex(ValueError, 'Inconsistent'):
            self.collect([timings, {'create': ['GET', '/b']}], result, 'request-creation.php')
        with self.assertRaisesRegex(ValueError, 'Missing'):
            self.collect([timings, {'different': 0}], result, 'request-creation.php')

    def test_report_only_changes_the_exit_status_for_timing_losses(self):
        def run(*options):
            with tempfile.TemporaryDirectory() as tmp:
                root = Path(tmp)
                (root / 'rust').mkdir()
                (root / 'rust/baseline.json').write_text('{"commit":"abc"}')
                argv = ['benchmark', '--rounds', '3', '--all', '--extension', str(root), *options]
                with (
                    patch.object(benchmarks, 'ROOT', root),
                    patch.object(benchmarks, 'extract_reference'),
                    patch.object(benchmarks, 'collect', return_value=({'case': 1}, None)) as collect,
                    patch('sys.argv', argv),
                    redirect_stdout(io.StringIO()) as output,
                ):
                    status = benchmarks.main()
                self.assertEqual(6, collect.call_count)
                scripts = collect.call_args.args[3]
                self.assertEqual(1 + len(benchmarks.GROUPS), len(scripts))
                self.assertEqual(len(scripts), len({script for script, _ in scripts}))
                self.assertIn('Cases without a measured gain: case', output.getvalue())
                return status

        self.assertEqual(1, run())
        self.assertEqual(0, run('--report-only'))

    def test_summary_lists_ties_and_losses_in_descending_ratio_order(self):
        with tempfile.TemporaryDirectory() as directory:
            summary = Path(directory, 'summary.md')
            summary.write_text('Existing summary\n')
            benchmarks.write_summary(summary, 'abc', 5, 3000, [
                ('faster', 3, 1), ('tie', 10, 10), ('slowest', 1, 3), ('slower', 10, 12),
            ])
            text = summary.read_text()
        self.assertTrue(text.startswith('Existing summary\n'))
        self.assertIn('1 of 4', text)
        self.assertNotIn('| faster |', text)
        self.assertLess(text.index('| slowest |'), text.index('| slower |'))
        self.assertLess(text.index('| slower |'), text.index('| tie |'))
