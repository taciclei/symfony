import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest


SPEC = importlib.util.spec_from_file_location("check_tests", Path(__file__).parents[1] / "tools/check-tests.py")
CHECK = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(CHECK)


class IntegrityTest(unittest.TestCase):
    def test_detects_changes_and_deletions_without_touching_upstream_tests(self):
        original = b"unchanged test fixture\n"
        digest = subprocess.run(["git", "hash-object", "--stdin"], input=original, capture_output=True, check=True).stdout.decode().strip()
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "ExampleTest.php"
            path.write_bytes(original)
            self.assertIsNone(CHECK.verify_file(path, "100644", digest))
            path.write_bytes(original + b"modified\n")
            self.assertEqual("content changed", CHECK.verify_file(path, "100644", digest))
            path.unlink()
            self.assertIsNotNone(CHECK.verify_file(path, "100644", digest))

    def test_detects_executable_mode_changes(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "phpunit"
            path.write_bytes(b"runner\n")
            path.chmod(0o644)
            self.assertEqual("executable mode changed", CHECK.verify_file(path, "100755", ""))

    def test_detects_replacing_a_file_with_a_symlink(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "ExampleTest.php"
            path.symlink_to("missing")
            self.assertEqual("file type changed", CHECK.verify_file(path, "100644", ""))

    def test_protects_tests_fixtures_and_suite_configuration(self):
        for path in ("src/A/Tests/ExampleTest.php", "src/A/Tests/Fixtures/data.json", "src/A/Fixtures/binary", "src/A/phpunit.xml.dist", "phpunit.xml.dist", "phpunit"):
            with self.subTest(path=path):
                self.assertTrue(CHECK.is_protected(path))
        self.assertFalse(CHECK.is_protected("src/A/Implementation.php"))


if __name__ == "__main__":
    unittest.main()
