import importlib.util
from pathlib import Path
import sys
import threading
import unittest
from unittest.mock import Mock, call, patch


TOOLS = Path(__file__).parents[1] / "tools"
SPEC = importlib.util.spec_from_file_location("lifecycle", TOOLS / "test-event-dispatcher-lifecycle.py")
LIFECYCLE = importlib.util.module_from_spec(SPEC)
with patch.object(sys, "path", [str(TOOLS), *sys.path]):
    SPEC.loader.exec_module(LIFECYCLE)


class CliProbesTest(unittest.TestCase):
    def test_one_worker_keeps_the_call_order(self):
        probes = Mock()
        LIFECYCLE.run_cli_probes([probes.first, probes.second], "root", "php", "ext", 1)
        self.assertEqual([call.first("root", "php", "ext"), call.second("root", "php", "ext")],
                         probes.mock_calls)

    def test_parallel_groups_overlap_and_all_finish_once(self):
        ready = threading.Barrier(2, timeout=10)
        threads = set()
        finished = []
        lock = threading.Lock()

        def probe(name):
            def run(root, php, extension):
                ready.wait()
                with lock:
                    threads.add(threading.get_ident())
                    finished.append((name, root, php, extension))
            return run

        LIFECYCLE.run_cli_probes([probe(i) for i in range(6)], "root", "php", "ext", 2)
        self.assertEqual(2, len(threads))
        self.assertCountEqual([(i, "root", "php", "ext") for i in range(6)], finished)

    def test_error_in_a_later_group_fails_the_run(self):
        failed = Mock(side_effect=RuntimeError("isolated probe failed"))
        with self.assertRaisesRegex(RuntimeError, "isolated probe failed"):
            LIFECYCLE.run_cli_probes([Mock(), failed, Mock()], "root", "php", "ext", 2)
