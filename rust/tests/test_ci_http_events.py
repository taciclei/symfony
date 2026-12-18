import os
from pathlib import Path
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).parents[1] / "tools/ci-responses.sh"


class HttpEventsTest(unittest.TestCase):
    def run_checks(self, stop, summary=True):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            php = directory / "php"
            php.write_text(r"""#!/bin/sh
case "$*" in
    *vendor/bin/phpunit*)
        case "$*" in
            *"--log-events-text php://fd/3"*) ;;
            *) exit 99 ;;
        esac
        echo 'Test Preparation Started (PreviousTest::testFirst)' >&3
        echo 'Test Finished (PreviousTest::testFirst)' >&3
        echo 'Test Preparation Started (App\Tests\ExampleTest::testLast"private | provider")' >&3
        echo 'Test Prepared (App\Tests\ExampleTest::testLast"private | provider")' >&3
        case "$STOP" in
            session) exit 139 ;;
            plain) exit 1 ;;
        esac
        case "$*" in
            *Tests/UriSignerTest.php*) [ "$STOP" != main ] || exit 139 ;;
            *UriSignerBoundaryTest.php*) [ "$STOP" != signer ] || exit 139 ;;
        esac
        ;;
    *stack-methods-jit.php*) [ "$STOP" != next ] || exit 139 ;;
esac
""")
            php.chmod(0o700)
            env = {"PATH": f"{tmp}:/usr/bin:/bin", "STOP": stop}
            report = directory / "summary"
            if summary:
                env["GITHUB_STEP_SUMMARY"] = str(report)
            proc = subprocess.run(["/bin/bash", str(SCRIPT)], cwd=directory, env=env, capture_output=True, text=True)
            return proc.returncode, proc.stderr, report.read_text() if summary else ""

    def test_signal_preserves_status_and_only_reports_the_last_test_name(self):
        for stop in ("session", "main", "signer"):
            for summary in (False, True):
                with self.subTest(stop=stop, summary=summary):
                    status, stderr, report = self.run_checks(stop, summary)
                    self.assertEqual(139, status, stderr)
                    name = r"App\Tests\ExampleTest::testLast"
                    self.assertIn(name, stderr)
                    self.assertEqual(summary, name in report)
                    self.assertNotIn("private", stderr + report)
                    self.assertNotIn("PreviousTest", stderr + report)

    def test_later_process_and_normal_test_failure_do_not_blame_the_last_case(self):
        for stop, expected in (("next", 139), ("plain", 1)):
            with self.subTest(stop=stop):
                status, stderr, report = self.run_checks(stop)
                self.assertEqual(expected, status, stderr)
                self.assertIn(f"Failed (exit {expected})", report)
                self.assertNotIn("testLast", stderr + report)
