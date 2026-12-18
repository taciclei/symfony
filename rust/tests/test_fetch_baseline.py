from functools import partial
import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch


SPEC = importlib.util.spec_from_file_location("fetch_baseline", Path(__file__).parents[1] / "tools/fetch-baseline.py")
FETCH = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(FETCH)


class FetchBaselineTest(unittest.TestCase):
    def test_only_fetches_a_missing_commit_and_keeps_the_checkout(self):
        with tempfile.TemporaryDirectory() as directory:
            origin = Path(directory) / "origin.git"
            repo = Path(directory) / "ci.git"

            def git(path, *args):
                return subprocess.run(
                    ["git", "-C", str(path), *args], input="", text=True, capture_output=True, check=True,
                ).stdout.strip()

            for path in (origin, repo):
                path.mkdir()
                git(path, "init", "--bare", "--object-format=sha1")
            tree = git(origin, "mktree")
            create = ["-c", "user.name=CI", "-c", "user.email=ci@example.test", "commit-tree", tree, "-m", "snapshot"]
            baseline = git(origin, *create)
            tip = git(origin, *create, "-p", baseline)
            git(origin, "update-ref", "HEAD", tip)
            git(repo, "remote", "add", "origin", origin.as_uri())
            git(repo, "fetch", "--depth=1", "origin", "HEAD")
            git(repo, "update-ref", "HEAD", tip)
            with self.assertRaises(subprocess.CalledProcessError):
                git(repo, "cat-file", "-e", baseline)

            FETCH.ensure_baseline(repo, baseline)
            self.assertEqual("commit", git(repo, "cat-file", "-t", baseline))
            self.assertEqual(tip, git(repo, "rev-parse", "HEAD"))
            self.assertEqual(tip, git(repo, "rev-parse", "FETCH_HEAD"))

            git(repo, "remote", "remove", "origin")
            FETCH.ensure_baseline(repo, baseline)
            quiet = partial(subprocess.run, stderr=subprocess.PIPE)
            with patch.object(subprocess, "run", quiet), self.assertRaises(subprocess.CalledProcessError):
                FETCH.ensure_baseline(repo, "a" * 40)

    def test_rejects_revisions_and_options(self):
        for value in ("HEAD", "refs/heads/8.3", "--all", "a" * 39, "f" * 40 + "\n", None):
            with self.subTest(value=value), self.assertRaises(ValueError):
                FETCH.ensure_baseline(Path.cwd(), value)
