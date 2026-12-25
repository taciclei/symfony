import importlib.util
from pathlib import Path
import tempfile
import unittest
import zipfile

SOURCE = Path(__file__).parents[1] / "tools/build-package.py"
SPEC = importlib.util.spec_from_file_location("build_package", SOURCE)
package = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(package)


class BuildPackageTest(unittest.TestCase):
    def test_names_describe_the_php_build(self):
        php = {"version": "8.5", "zts": False, "debug": False}
        self.assertEqual("php8.5-arm64-linux-glibc-nodebug-nts",
                         package.target(php, "linux", "aarch64", "glibc"))
        php = {"version": "8.4", "zts": True, "debug": True}
        self.assertEqual("php8.4-x86_64-darwin-bsdlibc-debug-zts",
                         package.target(php, "darwin", "x86_64", "bsdlibc"))

    def test_only_system_libraries_are_accepted(self):
        self.assertEqual([], package.foreign(["libc.so.6", "libgcc_s.so.1", "ld-linux-aarch64.so.1"], "linux"))
        self.assertEqual(["libpcre2-8.so.0", "libcurl.so.4"],
                         package.foreign(["libpcre2-8.so.0", "libc.so.6", "libcurl.so.4"], "linux"))
        self.assertEqual(["/opt/homebrew/lib/libpcre2-8.0.dylib"], package.foreign(
            ["/usr/lib/libSystem.B.dylib", "/opt/homebrew/lib/libpcre2-8.0.dylib"], "darwin"))

    def test_archives_do_not_depend_on_the_date(self):
        with tempfile.TemporaryDirectory() as folder:
            paths = [Path(folder, name) for name in ("a.zip", "b.zip")]
            files = {"tool": (b"x", 0o755), "LICENSE": (b"MIT", 0o644)}
            package.archive(paths[0], files)
            package.archive(paths[1], dict(reversed(files.items())))
            self.assertEqual(paths[0].read_bytes(), paths[1].read_bytes())
            with zipfile.ZipFile(paths[0]) as content:
                self.assertEqual(0o755, content.getinfo("tool").external_attr >> 16 & 0o777)


if __name__ == "__main__":
    unittest.main()
