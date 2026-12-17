from collections import Counter
import importlib.util
from pathlib import Path
import subprocess
import sys
import unittest
from unittest.mock import patch


SPEC = importlib.util.spec_from_file_location("check_quality", Path(__file__).parents[1] / "tools/check-quality.py")
QUALITY = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(QUALITY)


class QualityStagesTest(unittest.TestCase):
    def commands(self, *args, missing=()):
        def resolve(name):
            if name in missing:
                raise FileNotFoundError(name)
            return name

        with patch.object(sys, "argv", ["check-quality.py", *args]), patch.object(QUALITY, "executable", resolve), \
                patch.object(subprocess, "run") as run, patch("builtins.print"):
            self.assertEqual(0, QUALITY.main())

        for call in run.call_args_list:
            self.assertTrue(call.kwargs["check"])
            self.assertEqual("/usr/bin/cc", call.kwargs["env"]["CC"])
        return [tuple(call.args[0]) for call in run.call_args_list]

    def test_ci_stages_cover_the_default_checks_once(self):
        default = self.commands()
        stages = []
        for stage in ("build", "lint", "guards", "event-dispatcher"):
            commands = self.commands("--stage", stage)
            self.assertTrue(commands)
            stages.extend(commands)
        self.assertEqual(Counter(default), Counter(stages))

    def test_release_checks_integrity_before_building_without_the_linter(self):
        guard, build = self.commands("--stage", "build", missing=("cargo-deny",))
        self.assertEqual((sys.executable, "rust/tools/check-tests.py"), guard)
        self.assertEqual(("cargo", "build"), build[:2])
        self.assertIn("--locked", build)
        self.assertIn("--release", build)

    def test_component_comparison_uses_the_built_library_without_build_tools(self):
        command, = self.commands("--stage", "event-dispatcher", missing=("php-config", "cargo-deny"))
        self.assertEqual((sys.executable, "rust/tools/test-event-dispatcher.py"), command[:2])
        self.assertIn("--extension", command)
        self.assertEqual("release", Path(command[-1]).parent.name)

    def test_failed_checks_still_raise(self):
        with patch.object(sys, "argv", ["check-quality.py", "--stage", "guards"]), \
                patch.object(subprocess, "run", side_effect=subprocess.CalledProcessError(1, ["python"])), \
                patch("builtins.print"), self.assertRaises(subprocess.CalledProcessError):
            QUALITY.main()


if __name__ == "__main__":
    unittest.main()
