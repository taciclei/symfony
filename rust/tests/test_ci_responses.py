from pathlib import Path
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).parents[1] / "tools/ci-responses.sh"


class HttpChecksTest(unittest.TestCase):
    def run_checks(self, backend, *, fail_at=0, summary=True):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            php = directory / "php"
            php.write_text(r"""#!/bin/sh
printf '%s' "$*" | tr '\n' ' ' >> calls
echo >> calls
echo "| diagnostic | keep in logs |"
if [ "$(wc -l < calls)" -eq "$FAIL_AT" ]; then
    echo "failed check" >&2
    exit 42
fi
case "$*" in
    *stack-methods-jit.php*) echo "RequestStack tracing JIT passed 4096 iterations." ;;
    *vendor/bin/phpunit*) echo "OK (123 tests, 456 assertions)" ;;
esac
""")
            php.chmod(0o700)
            env = {"PATH": f"{tmp}:/usr/bin:/bin", "FAIL_AT": str(fail_at)}
            report = directory / "summary"
            if summary:
                env["GITHUB_STEP_SUMMARY"] = str(report)
            extension = ["test.so"] if backend == "rust" else []
            result = subprocess.run(
                ["/bin/bash", str(SCRIPT), *extension], cwd=directory, env=env,
                capture_output=True, text=True,
            )
            calls = (directory / "calls").read_text().splitlines()
            for call in calls:
                self.assertEqual(backend == "rust", "extension=test.so" in call)
            self.assertEqual(len(calls), result.stdout.count("keep in logs"))
            self.assertEqual(summary, report.exists())
            return result, calls, report.read_text() if summary else ""

    def test_summary_separates_backends_and_only_copies_known_counters(self):
        for backend in ("php", "rust"):
            result, calls, report = self.run_checks(backend)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertIn(f"### HttpFoundation ({backend})", report)
            self.assertEqual(2, report.count("RequestStack tracing JIT passed 4096 iterations."))
            self.assertIn("| PHPUnit with preload | OK (123 tests, 456 assertions) |", report)
            self.assertNotIn("diagnostic", report)
            self.assertIn("locale-dispatch.php", "\n".join(calls))
            self.assertIn("locale-preload.php", calls[-1])

    def test_each_failed_command_keeps_its_status_and_stops_the_job(self):
        for backend in ("php", "rust"):
            result, expected, report = self.run_checks(backend)
            self.assertEqual(0, result.returncode, result.stderr)
            rows = [line for line in report.splitlines() if line.startswith("| ")][2:]
            self.assertEqual(len(expected), len(rows))
            for position, row in enumerate(rows, 1):
                with self.subTest(backend=backend, step=row):
                    result, calls, partial = self.run_checks(backend, fail_at=position)
                    self.assertEqual(42, result.returncode)
                    self.assertIn("failed check", result.stderr)
                    self.assertEqual(position, len(calls))
                    label = row.split("|")[1].strip()
                    self.assertTrue(partial.endswith(f"| {label} | Failed (exit 42) |\n"))

    def test_local_execution_keeps_the_failure_without_a_summary(self):
        result, calls, _ = self.run_checks("rust", fail_at=2, summary=False)
        self.assertEqual(42, result.returncode)
        self.assertIn("failed check", result.stderr)
        self.assertEqual(2, len(calls))
