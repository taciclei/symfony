import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import textwrap
import unittest


WORKFLOW = Path(__file__).resolve().parents[2] / ".github/workflows/rust-event-dispatcher.yml"


class HttpJobsTest(unittest.TestCase):
    def test_native_http_and_dispatcher_run_independently_on_the_verified_build(self):
        workflow = WORKFLOW.read_text()
        components = workflow.split("\n  components:\n", 1)[1].split("\n  servers:\n", 1)[0]
        self.assertIn("needs: build", components)
        self.assertIn("fail-fast: false", components)
        runtime = components.split("- name: Install the test runtime\n", 1)[1].split("- name:", 1)[0]
        self.assertIn("composer install --working-dir=rust/test-runtime", runtime)
        commands = {
            "http-preload": "bash rust/tools/ci-responses.sh rust/target/release/libsymfony_rust.so",
            "event-dispatcher": "python3 rust/tools/check-quality.py --stage event-dispatcher",
        }
        for suite, command in commands.items():
            with self.subTest(suite=suite):
                self.assertEqual(1, components.count(f"- suite: {suite}\n"))
                self.assertIn(f"matrix.suite == '{suite}'", runtime)
                self.assertIn(f"if: matrix.suite == '{suite}'\n        run: {command}\n", components)
                self.assertLess(components.index("Verify the shared build"), components.index(command))

    def test_compatibility_requires_every_reported_result_and_detects_missing_jobs(self):
        job = WORKFLOW.read_text().split("\n  compatibility:\n", 1)[1]
        self.assertIn("if: ${{ !cancelled() }}", job)
        self.assertIn("JOBS: ${{ toJSON(needs) }}", job)
        needs = job.split("needs: [", 1)[1].split("]", 1)[0].split(", ")
        self.assertIn("components", needs)
        script = textwrap.dedent(job.split("        run: |\n", 1)[1])
        with tempfile.TemporaryDirectory() as directory:
            summary = Path(directory) / "summary"
            for name in needs:
                for result in ("success", "failure", "skipped", "cancelled", "missing"):
                    with self.subTest(job=name, result=result):
                        jobs = {key: {"result": "success"} for key in needs}
                        if result == "missing":
                            del jobs[name]
                        else:
                            jobs[name]["result"] = result
                        summary.write_text("")
                        proc = subprocess.run([sys.executable, "-c", script], capture_output=True, text=True,
                                              env=dict(os.environ, JOBS=json.dumps(jobs), GITHUB_STEP_SUMMARY=str(summary)))
                        self.assertEqual(0 if result == "success" else 1, proc.returncode, proc.stderr)
                        self.assertIn(f"| {name} | {result} |", summary.read_text())
                        self.assertEqual(result != "success", "::error::" in proc.stdout)
