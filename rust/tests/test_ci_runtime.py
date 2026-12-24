from pathlib import Path
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).parents[1] / "tools/ci-runtime.sh"


class RuntimeSetupTest(unittest.TestCase):
    def install(self, suite, *, version="8.5.14", mongo="mongodb", missing=(), fail=False):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            commands = {
                "php": "echo 8.5.14",
                "php-fpm8.5": """case "$1" in
    -v) echo "PHP $VERSION (fpm-fcgi) (NTS)" ;;
    -m) printf '%s\\n' 'Zend OPcache' session pdo_sqlite memcached "$MONGO" ;;
    *) exit 1 ;;
esac""",
                "redis-server": "exit 1",
                "memcached": "exit 1",
                "sudo": 'echo "$@" >> calls\n[ "$FAIL" != yes ]',
            }
            for name, body in commands.items():
                if name not in missing:
                    path = directory / name
                    path.write_text("#!/bin/sh\n" + body + "\n")
                    path.chmod(0o700)
            (directory / "grep").symlink_to("/usr/bin/grep")
            result = subprocess.run(
                ["/bin/bash", str(SCRIPT)], cwd=directory, capture_output=True, text=True,
                env={"PATH": tmp, "SUITE": suite, "VERSION": version, "MONGO": mongo,
                     "FAIL": "yes" if fail else "no"},
            )
            self.assertEqual(fail, result.returncode != 0, result.stderr)
            calls = directory / "calls"
            return calls.read_text().splitlines() if calls.exists() else []

    def test_existing_services_and_matching_fpm_need_no_packages(self):
        for suite in ("standard", "authoritative"):
            self.assertEqual([], self.install(suite))

    def test_http_foundation_only_installs_missing_servers(self):
        self.assertEqual(["apt-get update", "apt-get install -y memcached"],
                         self.install("http-foundation", missing=("memcached", "php-fpm8.5")))

    def test_incomplete_or_mismatched_fpm_uses_the_package_install(self):
        for options in ({"missing": ("php-fpm8.5",)}, {"version": "8.5.13"}, {"mongo": "mongodb-extra"}):
            self.assertEqual(["add-apt-repository --yes --no-update ppa:ondrej/php",
                              "apt-get update", "apt-get install -y php8.5-fpm"],
                             self.install("standard", **options))

    def test_package_failure_stops_the_job(self):
        self.assertEqual(["apt-get update"], self.install("authoritative", missing=("redis-server",), fail=True))
