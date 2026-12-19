from pathlib import Path
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).parents[1] / "tools/ci-runtime.sh"
DOWNLOAD = "apt-get install -y --download-only redis-server memcached"
INSTALL = "apt-get install -y redis-server memcached"


class RunnerIndexTest(unittest.TestCase):
    def setup_services(self, *, suite="http-foundation", fail=(), extra=(), with_fpm=False):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            if with_fpm:
                commands = {
                    "redis-server": "exit 1",
                    "php": "echo 8.5.14",
                    "php-fpm8.5": """case "$1" in
    -v) echo "PHP 8.5.14 (fpm-fcgi) (NTS)" ;;
    -m) printf '%s\\n' 'Zend OPcache' session pdo_sqlite memcached mongodb ;;
    *) exit 1 ;;
esac""",
                }
                for name, body in commands.items():
                    path = directory / name
                    path.write_text("#!/bin/sh\n" + body + "\n")
                    path.chmod(0o700)
                (directory / "grep").symlink_to("/usr/bin/grep")
            sudo = directory / "sudo"
            sudo.write_text("""#!/bin/sh
echo "$*" >> calls
case "$*" in
    *--download-only*) exit "$DOWNLOAD" ;;
    "apt-get update") exit "$UPDATE" ;;
    "apt-get install "*) exit "$INSTALL" ;;
esac
""")
            sudo.chmod(0o700)
            result = subprocess.run(
                ["/bin/bash", str(SCRIPT), "--prefer-runner-index", *extra],
                cwd=directory, capture_output=True, text=True,
                env={"PATH": tmp, "SUITE": suite, **{
                    step: "1" if step in fail else "0" for step in ("DOWNLOAD", "UPDATE", "INSTALL")
                }},
            )
            calls = directory / "calls"
            return result.returncode, calls.read_text().splitlines() if calls.exists() else []

    def test_available_packages_skip_the_refresh(self):
        self.assertEqual((0, [DOWNLOAD, INSTALL]), self.setup_services())

    def test_matching_fpm_only_downloads_missing_packages(self):
        for suite in ("standard", "authoritative"):
            self.assertEqual((0, ["apt-get install -y --download-only memcached", "apt-get install -y memcached"]),
                             self.setup_services(suite=suite, with_fpm=True))

    def test_stale_index_triggers_one_refresh(self):
        self.assertEqual((0, [DOWNLOAD, "apt-get update", INSTALL]),
                         self.setup_services(fail=("DOWNLOAD",)))

    def test_new_php_repository_always_refreshes(self):
        for suite in ("standard", "authoritative"):
            self.assertEqual((0, ["add-apt-repository --yes --no-update ppa:ondrej/php",
                                  "apt-get update", INSTALL + " php8.5-fpm"]),
                             self.setup_services(suite=suite))

    def test_failed_refresh_stops_before_installation(self):
        self.assertEqual((1, [DOWNLOAD, "apt-get update"]),
                         self.setup_services(fail=("DOWNLOAD", "UPDATE")))

    def test_failed_installation_stops_without_retrying(self):
        self.assertEqual((1, [DOWNLOAD, INSTALL]), self.setup_services(fail=("INSTALL",)))
        self.assertEqual((1, [DOWNLOAD, "apt-get update", INSTALL]),
                         self.setup_services(fail=("DOWNLOAD", "INSTALL")))

    def test_unknown_argument_stops_before_apt(self):
        self.assertEqual((1, []), self.setup_services(extra=("--typo",)))
