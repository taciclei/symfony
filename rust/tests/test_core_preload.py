from contextlib import redirect_stdout
import importlib.util
from io import StringIO
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch


spec = importlib.util.spec_from_file_location("core", Path(__file__).parents[1] / "tools/test-event-dispatcher-integrations.py")
core = importlib.util.module_from_spec(spec)
spec.loader.exec_module(core)


class CorePreloadTest(unittest.TestCase):
    def test_missing_classes_and_wrong_backend_fail_before_phpunit(self):
        for state in ("[true,true,true,true]", "[false,false,true,true]",
                      "[false,true,false,true]", "[false,true,true,false]"):
            with self.subTest(state=state), patch.object(core.subprocess, "check_output", return_value=state):
                with self.assertRaisesRegex(RuntimeError, "Unexpected extension or preload state"):
                    core.check_backend(["php"], Path.cwd(), {}, False, True)

    def test_early_suites_and_comparison_use_separate_reports(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "rust").mkdir()
            extension = root / "extension.so"
            extension.touch()
            with redirect_stdout(StringIO()), patch.object(core, "__file__", str(root / "rust/tools/script.py")), \
                    patch.object(core, "read_results", return_value=[("Test", "case", "1", False)]) as read, \
                    patch.object(core, "check_backend") as probe, \
                    patch.object(core.subprocess, "run") as run, \
                    patch.dict(core.os.environ, {"GITHUB_STEP_SUMMARY": str(root / "summary")}):
                for args, count in ((["--preload", "--php-only"], 4),
                                    (["--preload", "--extension", str(extension)], 8),
                                    (["--extension", str(extension)], 6)):
                    with self.subTest(args=args), patch.object(core.sys, "argv", ["core", *args]):
                        run.reset_mock()
                        probe.reset_mock()
                        self.assertEqual(0, core.main())
                        suites = [c.args[0] for c in run.call_args_list if "--log-junit" in c.args[0]]
                        self.assertEqual(count, len(suites))
                        self.assertEqual(count, probe.call_count)
                        self.assertEqual(count, len({cmd[cmd.index("--log-junit")+1] for cmd in suites}))
                        for check, cmd in zip(probe.call_args_list, suites):
                            self.assertEqual(check.args[0], cmd[:len(check.args[0])])
                            self.assertEqual("--preload" in args, "opcache.enable_cli=1" in cmd)
                            self.assertEqual("--preload" in args, "opcache.revalidate_freq=0" in cmd)
                            report = Path(cmd[cmd.index("--log-junit")+1]).name
                            self.assertEqual("--preload" in args, "-preload-" in report)
                            self.assertEqual(check.args[3], report.startswith("rust-"))
                # A different native assertion count must fail before summary publication.
                read.side_effect = [[("Test", "case", "1", False)], [("Test", "case", "2", False)]]
                with patch.object(core.sys, "argv", ["core", "--preload", "--extension", str(extension)]):
                    with self.assertRaisesRegex(RuntimeError, "assertion counts"):
                        core.main()
                summary = (root / "summary").read_text()
                self.assertEqual(4, summary.count("(PHP)"))
                self.assertEqual(4, summary.count("(MATCH)"))
