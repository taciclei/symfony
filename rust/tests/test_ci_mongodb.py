from hashlib import sha256
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import textwrap
import unittest


ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "rust/tools/ci-mongodb.sh"
WORKFLOW = ROOT / ".github/workflows/rust-event-dispatcher.yml"


class MongoDBSetupTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix="server setup ")
        self.addCleanup(temporary.cleanup)
        self.directory = Path(temporary.name)
        self.tools = self.directory / "rust/tools"
        self.tools.mkdir(parents=True)
        self.environment = self.directory / "environment"
        self.extracted = self.directory / "extracted"
        # Exercise the actual checksum command against a tiny local package.
        script, count = re.subn(r"^sha256=[a-f0-9]{64}$", "sha256=" + sha256(b"package").hexdigest(),
                                SCRIPT.read_text(), flags=re.MULTILINE)
        self.assertEqual(1, count)
        (self.tools / SCRIPT.name).write_text(script)
        if not shutil.which("sha256sum"):
            self.command("sha256sum", 'exec shasum -a 256 "$@"')
        self.command("curl", """[ "$FAIL" != download ] || exit 22
while [ "$#" -gt 0 ] && [ "$1" != --output ]; do shift; done
[ "$#" -eq 3 ]
case "$3" in https://repo.mongodb.org/*_amd64.deb) ;; *) exit 2 ;; esac
printf package > "$2"
if [ "$FAIL" = checksum ]; then printf x >> "$2"; fi""")
        self.command("dpkg-deb", """[ "$1" = --extract ]
touch extracted
[ "$FAIL" != extract ] || exit 3
mkdir -p "$3/usr/bin"
cat > "$3/usr/bin/mongod" <<'SH'
#!/bin/sh
[ "$1" = --version ] && [ "$FAIL" != server ]
SH
chmod +x "$3/usr/bin/mongod"
""")
        self.command("composer", 'echo "$2" >> installs\n[ "$FAIL" != "$2" ] || exit 4')
        self.command("php", '[ "$FAIL" != autoload ] || exit 5')

    def command(self, name, body):
        path = self.tools / name
        path.write_text("#!/bin/sh\nset -eu\n" + body + "\n")
        path.chmod(0o755)

    def install(self, fail=""):
        workflow = WORKFLOW.read_text()
        start = workflow.index("          bash rust/tools/ci-mongodb.sh &")
        commands = textwrap.dedent(workflow[start:workflow.index("\n      - name:", start)])
        env = dict(os.environ, PATH=str(self.tools) + os.pathsep + os.environ["PATH"],
                   RUNNER_TEMP=str(self.directory), GITHUB_ENV=str(self.environment), FAIL=fail)
        return subprocess.run(["bash", "-e", "-c", commands], cwd=self.directory, env=env,
                              capture_output=True, text=True, timeout=15)

    def test_only_a_verified_executable_is_published(self):
        result = self.install()
        self.assertEqual(0, result.returncode, result.stderr)
        key, value = self.environment.read_text().strip().split("=", 1)
        self.assertEqual("MONGODB_SERVER", key)
        self.assertTrue(Path(value).is_file())
        self.assertEqual(self.directory, Path(value).parents[3])
        self.assertFalse(list(self.directory.glob("*/server.deb")))
        self.assertEqual(3, WORKFLOW.read_text().count('--mongodb-server "$MONGODB_SERVER"'))

    def test_download_and_checksum_failures_stop_before_extraction(self):
        for failure, code in (("download", 22), ("checksum", 1)):
            with self.subTest(failure=failure):
                self.assertEqual(code, self.install(failure).returncode)
                self.assertFalse(self.extracted.exists())
                self.assertFalse(self.environment.exists())

    def test_extraction_and_version_failures_do_not_publish_a_path(self):
        for failure in ("extract", "server"):
            with self.subTest(failure=failure):
                self.assertNotEqual(0, self.install(failure).returncode)
                self.assertFalse(self.environment.exists())

    def test_each_runtime_and_autoload_check_must_succeed(self):
        for failure in ("--working-dir=rust/test-runtime", "--working-dir=rust/integration-runtime", "autoload"):
            with self.subTest(failure=failure):
                self.assertEqual(5 if failure == "autoload" else 4, self.install(failure).returncode)
