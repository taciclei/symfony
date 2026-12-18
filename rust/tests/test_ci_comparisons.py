import os
from pathlib import Path
import subprocess
import tempfile
import textwrap
import unittest


WORKFLOWS = Path(__file__).resolve().parents[2] / ".github/workflows"


def integration_step(name):
    workflow = (WORKFLOWS / "integration-tests.yml").read_text()
    start = workflow.index(f"      - name: {name}\n")
    step = workflow[start:].split("\n      - name:", 1)[0]
    return textwrap.dedent(step.split("        run: |\n", 1)[1])


class ComparisonJobsTest(unittest.TestCase):
    def test_kernel_modes_run_on_separate_build_consumers(self):
        workflow = (WORKFLOWS / "rust-event-dispatcher.yml").read_text()
        components = workflow.split("\n  components:\n", 1)[1].split("\n  servers:\n", 1)[0]
        self.assertIn("needs: build", components)
        self.assertIn("fail-fast: false", components)
        for suite, flags in (("kernel", ""), ("kernel-preload", "--preload ")):
            with self.subTest(suite=suite):
                self.assertIn(f"- suite: {suite}\n", components)
                self.assertIn(f"if: matrix.suite == '{suite}'\n"
                              f"        run: python3 rust/tools/test-event-dispatcher-integrations.py "
                              f"{flags}--extension rust/target/release/libsymfony_rust.so", components)

    def test_both_integration_jobs_are_required(self):
        script = integration_step("Require both integration jobs to pass")
        for services in ("success", "failure", "skipped", "cancelled"):
            for kmip in ("success", "failure", "skipped", "cancelled"):
                with self.subTest(services=services, kmip=kmip):
                    result = subprocess.run(["bash", "-eo", "pipefail", "-c", script],
                                            env=dict(os.environ, SERVICES=services, KMIP=kmip),
                                            capture_output=True, text=True)
                    self.assertEqual(0 if services == kmip == "success" else 1, result.returncode, result.stderr)

    def test_translation_diff_distinguishes_changes_from_missing_history(self):
        script = integration_step("Check for changes in translation files")
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / "output"
            for status, expected in ((0, "changed=false"), (1, "changed=true"), (128, "")):
                with self.subTest(status=status):
                    output.write_text("")
                    result = subprocess.run(["bash", "-eo", "pipefail", "-c", f"git() {{ return {status}; }}\n" + script],
                                            env=dict(os.environ, GITHUB_OUTPUT=str(output)),
                                            capture_output=True, text=True)
                    self.assertEqual(128 if status == 128 else 0, result.returncode, result.stderr)
                    self.assertEqual(expected, output.read_text().strip())
