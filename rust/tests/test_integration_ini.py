import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch


spec = importlib.util.spec_from_file_location("integration_ini", Path(__file__).parents[1] / "tools/integration_ini.py")
ini = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ini)


class IntegrationIniTest(unittest.TestCase):
    def test_isolation_preserves_order_settings_and_required_modules(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            main, first, last = root / "php.ini", root / "one.ini", root / "two.ini"
            main.write_text('zend_extension="xdebug.so"\nmemory_limit=128M\n')
            first.write_text("extension = absent.so ; optional\nextension=redis.so\n")
            last.write_bytes(b"; extension=absent.so\n; \xff\nmemory_limit=512M\n")
            (root / "redis.so").touch()
            state = [str(main), f"{first},\n{last}\n", str(root), sorted(ini.REQUIRED), ["Zend OPcache"]]
            error = "Failed loading Zend extension 'xdebug.so'\nUnable to load dynamic library 'absent.so'"
            initial = {"PHP_INI_SCAN_DIR": str(root)}
            with patch.object(ini, "probe", side_effect=[(state, error), (state, "")]):
                env = ini.integration_env("php", root / "copy", initial)
            self.assertEqual("memory_limit=128M\n", Path(env["PHPRC"]).read_text())
            self.assertEqual([b"extension=redis.so\n", last.read_bytes()],
                             [p.read_bytes() for p in sorted(Path(env["PHP_INI_SCAN_DIR"]).glob("*.ini"))])
            self.assertEqual({"PHP_INI_SCAN_DIR": str(root)}, initial)
            self.assertIn("xdebug.so", main.read_text())
            self.assertIn("absent.so", first.read_text())

    def test_clean_configuration_is_reused_and_real_errors_fail(self):
        state = [False, False, ".", sorted(ini.REQUIRED), []]
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            with patch.object(ini, "probe", return_value=(state, "")):
                self.assertEqual({}, ini.integration_env("php", root, {}))
            with patch.object(ini, "probe", return_value=(state, "unexpected startup warning")):
                with self.assertRaisesRegex(RuntimeError, "unexpected startup"):
                    ini.integration_env("php", root, {})
            with patch.object(ini, "probe", return_value=([False, False, ".", [], []], "")):
                with self.assertRaisesRegex(RuntimeError, "Missing integration"):
                    ini.integration_env("php", root, {})

    def test_subsequent_warnings_or_module_changes_are_fatal(self):
        state = [False, False, ".", sorted(ini.REQUIRED), []]
        for modules, warning in (([], ""), (state[3], "remaining warning")):
            with self.subTest(warning=warning), tempfile.TemporaryDirectory() as tmp:
                after = [False, False, ".", modules, []]
                with patch.object(ini, "probe", side_effect=[
                    (state, "Unable to load dynamic library 'absent.so'"), (after, warning),
                ]), self.assertRaisesRegex(RuntimeError, "changed extensions"):
                    ini.integration_env("php", Path(tmp), {})
