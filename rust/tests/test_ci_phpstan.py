import json
import os
from pathlib import Path
import subprocess
import tempfile
import textwrap
import unittest


WORKFLOW = Path(__file__).resolve().parents[2] / ".github/workflows/static-analysis.yml"


class PHPStanReportTest(unittest.TestCase):
    def collect(self, report, status):
        workflow = WORKFLOW.read_text()
        self.assertIn("run: *collect-phpstan", workflow)
        commands = workflow.split("run: &collect-phpstan |", 1)[1].split("\n      - name:", 1)[0]
        with tempfile.TemporaryDirectory() as directory:
            phpstan = Path(directory) / "vendor/bin/phpstan"
            phpstan.parent.mkdir(parents=True)
            phpstan.write_text('#!/bin/sh\necho "$SAMPLE"\nexit "$STATUS"\n')
            phpstan.chmod(0o755)
            return subprocess.run(["bash", "-eo", "pipefail", "-c", textwrap.dedent(commands)], cwd=directory,
                                  env=dict(os.environ, SAMPLE=report, STATUS=str(status), REPORT="report.json"),
                                  text=True, capture_output=True, timeout=10)

    def test_only_complete_results_reach_the_comparison(self):
        clean = {"totals": {"errors": 0, "file_errors": 0}, "errors": [], "files": {}}
        findings = {"totals": {"errors": 0, "file_errors": 1}, "errors": [],
                    "files": {"Example.php": {"messages": [{"message": "Type mismatch"}]}}}
        for report, status in ((clean, 0), (findings, 1)):
            with self.subTest(report=report):
                result = self.collect(json.dumps(report), status)
                self.assertEqual(0, result.returncode, result.stderr)
        for report, status in (("", 0), ("{", 1), ("{}", 0), (json.dumps(clean), 1), (json.dumps(findings), 0),
                               (json.dumps(dict(findings, files={})), 1),
                               (json.dumps(dict(findings, errors=["Internal error"])), 1)):
            with self.subTest(report=report, status=status):
                self.assertNotEqual(0, self.collect(report, status).returncode)
        self.assertEqual(137, self.collect(json.dumps(clean), 137).returncode)
