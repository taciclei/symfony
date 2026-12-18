import importlib.util
from pathlib import Path
from threading import Barrier, Event
import unittest

spec = importlib.util.spec_from_file_location('http_foundation_gate', Path(__file__).resolve().parents[1] / 'tools/test-http-foundation.py')
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


class HttpFoundationWorkersTest(unittest.TestCase):
    def test_serial_run_keeps_the_declared_order_and_stops_on_failure(self):
        started = []

        def run(name):
            started.append(name)
            if name == 'headers':
                raise RuntimeError(name)

        with self.assertRaisesRegex(RuntimeError, 'headers'):
            gate.run_suites(('upstream', 'headers', 'response'), run, 1)
        self.assertEqual(['upstream', 'headers'], started)

    def test_overlapping_suites_preserve_names_and_reports(self):
        barrier = Barrier(2, timeout=5)
        names = ('upstream', 'headers', 'response', 'cache')

        def run(name):
            barrier.wait()
            return name+'.xml'

        reports = gate.run_suites(names, run, 2)
        self.assertEqual(list(names), list(reports))
        self.assertEqual({name: name+'.xml' for name in names}, reports)

    def test_failure_is_propagated_after_other_workers_exit(self):
        barrier = Barrier(2, timeout=5)
        finished = Event()

        def run(name):
            barrier.wait()
            if name == 'upstream':
                raise RuntimeError('invalid report')
            finished.set()

        with self.assertRaisesRegex(RuntimeError, 'invalid report'):
            gate.run_suites(('upstream', 'headers'), run, 2)
        self.assertTrue(finished.is_set())
