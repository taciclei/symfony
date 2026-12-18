from hashlib import sha256
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).parents[1] / "tools/ci-services.sh"


class ServiceArchiveTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix="ci services ")
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.commands = self.root / "commands"
        self.commands.mkdir()
        self.command("sudo", '[ "$*" = "apt-get update" ]')
        self.command("apt-get", '[ "$1" = download ] && touch example.deb')
        self.command("dpkg-deb", """set -eu
[ "$1" = --extract ]
mkdir -p "$3/usr/bin" "$3/usr/lib"
for tool in redis-server redis-cli memcached; do
    cat > "$3/usr/bin/$tool" <<'SH'
#!/bin/sh
echo "${0##*/}:$LD_LIBRARY_PATH:$*"
SH
    chmod +x "$3/usr/bin/$tool"
done""")
        if not shutil.which("sha256sum"):
            self.command("sha256sum", 'exec shasum -a 256 "$@"')
        self.producer = self.root / "producer"
        self.consumer = self.root / "consumer"
        self.producer.mkdir()
        self.consumer.mkdir()
        self.path_file = self.consumer / "path"
        self.outputs = self.producer / "outputs"

    def command(self, name, script):
        path = self.commands / name
        path.write_text("#!/bin/sh\n" + script + "\n")
        path.chmod(0o700)

    def invoke(self, action, digest=""):
        env = dict(os.environ, PATH=str(self.commands) + os.pathsep + os.environ["PATH"],
                   RUNNER_TEMP=str(self.producer if action == "pack" else self.consumer),
                   GITHUB_OUTPUT=str(self.outputs), GITHUB_RUN_ATTEMPT="3",
                   GITHUB_PATH=str(self.path_file), SHA256=digest)
        return subprocess.run(["bash", str(SCRIPT), action], env=env, capture_output=True, text=True)

    def transfer(self):
        result = self.invoke("pack")
        self.assertEqual(0, result.returncode, result.stderr)
        archive = self.producer / "symfony-services.tar"
        digest = sha256(archive.read_bytes()).hexdigest()
        self.assertEqual({"sha256=" + digest, "attempt=3"}, set(self.outputs.read_text().splitlines()))
        shutil.copyfile(archive, self.consumer / archive.name)
        shutil.rmtree(self.producer)
        return digest

    def test_relocated_binaries_only_load_their_own_libraries(self):
        result = self.invoke("use", self.transfer())
        self.assertEqual(0, result.returncode, result.stderr)
        directory = self.consumer / "symfony-services/bin"
        self.assertEqual(str(directory) + "\n", self.path_file.read_text())
        for name in ("redis-server", "redis-cli", "memcached"):
            output = subprocess.check_output([directory / name, "config file"], text=True)
            self.assertTrue(output.startswith(name + ":" + str(directory) + "/../usr/lib/"))
            self.assertTrue(output.endswith(":config file\n"))

    def test_wrong_digest_prevents_extraction(self):
        self.transfer()
        for digest in ("", "a" * 64, "0" * 64 + " extra"):
            self.assertNotEqual(0, self.invoke("use", digest).returncode)
            self.assertFalse((self.consumer / "symfony-services").exists())
            self.assertFalse(self.path_file.exists())

    def test_missing_tool_prevents_publication(self):
        self.command("dpkg-deb", "exit 0")
        self.assertNotEqual(0, self.invoke("pack").returncode)
        self.assertFalse(self.outputs.exists())

    def test_download_failure_stops_before_extraction(self):
        self.command("apt-get", "exit 1")
        self.assertNotEqual(0, self.invoke("pack").returncode)
        self.assertFalse((self.producer / "symfony-services/usr").exists())
        self.assertFalse(self.outputs.exists())
