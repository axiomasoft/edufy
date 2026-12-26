#!/usr/bin/env python3
"""Contract and routing tests for .github/workflows/*, .github/actions/*, tools/ci/plan.py, and ci-gate.php."""

from __future__ import annotations

import json
import re
import subprocess
import sys
import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools/ci"))
import plan  # noqa: E402

SHA40 = re.compile(r"^[0-9a-f]{40}$")


def iter_steps(doc: dict):
    for job_name, job in (doc.get("jobs") or {}).items():
        for idx, step in enumerate(job.get("steps") or []):
            yield job_name, idx, step
    for idx, step in enumerate((doc.get("runs") or {}).get("steps") or []):
        yield "action", idx, step


class CiContractTest(unittest.TestCase):
    def test_all_workflows_and_actions_pin_third_party_uses_to_full_sha(self) -> None:
        files = sorted((ROOT / ".github/workflows").glob("*.yml")) + sorted((ROOT / ".github/actions").glob("*/action.yml"))
        self.assertGreater(len(files), 3)
        for path in files:
            doc = yaml.safe_load(path.read_text(encoding="utf-8"))
            self.assertIsInstance(doc, dict, str(path))
            if path.parent.name == "workflows":
                perms = doc.get("permissions")
                self.assertIsInstance(perms, dict, f"{path.name} must declare explicit permissions")
                if path.name in {"tests.yml", "docs.yml", "deep-checks.yml"}:
                    self.assertEqual(perms, {"contents": "read"}, f"{path.name} must default permissions to contents: read")
            for owner, idx, step in iter_steps(doc):
                uses = step.get("uses")
                if not uses or uses.startswith("./"):
                    continue
                self.assertIn("@", uses, f"{path}:{owner}[{idx}] missing @sha pin: {uses}")
                ref = uses.split("@", 1)[1].split(" ", 1)[0]
                self.assertRegex(ref, SHA40, f"{path}:{owner}[{idx}] must pin 40-char SHA, got {ref} ({uses})")

    def test_tests_yml_ci_gate_covers_every_job(self) -> None:
        doc = yaml.safe_load((ROOT / ".github/workflows/tests.yml").read_text(encoding="utf-8"))
        jobs = set(doc["jobs"].keys())
        self.assertIn("ci-gate", jobs)
        self.assertEqual(doc["jobs"]["ci-gate"]["name"], "CI gate")
        expected_needs = jobs - {"ci-gate"}
        actual_needs = set(doc["jobs"]["ci-gate"]["needs"])
        self.assertEqual(actual_needs, expected_needs)

        php_gate = (ROOT / "tools/tests/ci-gate.php").read_text(encoding="utf-8")
        for job in expected_needs:
            self.assertIn(f"'{job}'", php_gate, f"tools/tests/ci-gate.php ALL_JOBS missing {job}")

    def test_planner_routes_docs_only_pr(self) -> None:
        res = plan.route("pull_request", None, {"docs/development/ci.md", "AGENTS.md"}, [])
        self.assertTrue(res["docs_only"])
        self.assertEqual(res["jobs"], ["changes", "fast-gate", "preflight"])

    def test_planner_routes_shell_only_pr(self) -> None:
        res = plan.route("pull_request", None, {"tools/ci/shellcheck-all.sh"}, [])
        self.assertEqual(res["jobs"], ["changes", "dependencies", "fast-gate", "lint", "preflight"])

    def test_planner_routes_module_change_and_migration(self) -> None:
        res = plan.route(
            "pull_request",
            None,
            {"modules/school/Journal/database/migrations/2026_12_26_000001_test.php"},
            ["school"],
        )
        for req in ("isolation", "service-suites", "schema-squawk", "db-clean-install", "contracts", "phpstan"):
            self.assertIn(req, res["jobs"])
        self.assertNotIn("docker-security", res["jobs"])

    def test_planner_routes_push_main_to_full_set(self) -> None:
        res = plan.route("push", None, None, ["school", "ai"])
        self.assertTrue(res["full"])
        for req in ("workspace", "lint", "phpstan", "arch-quality", "contracts", "schema-squawk",
                    "db-clean-install", "test-contours", "isolation", "service-suites", "ci-negatives", "docker-security"):
            self.assertIn(req, res["jobs"])

    def test_planner_gate_enforces_required_and_rejects_failures(self) -> None:
        req = ["changes", "preflight", "fast-gate", "dependencies", "lint"]
        self.assertEqual(plan.evaluate(req, {j: "success" for j in req}), [])
        self.assertNotEqual(plan.evaluate(req, {**{j: "success" for j in req}, "lint": "skipped"}), [])
        self.assertNotEqual(plan.evaluate(req, {**{j: "success" for j in req}, "phpstan": "failure"}), [])
        self.assertNotEqual(plan.evaluate(req, {**{j: "success" for j in req}, "docker-security": "success"}), [])

    def test_ci_gate_php_respects_required_plan(self) -> None:
        req = ["changes", "preflight", "fast-gate"]
        needs = {
            "changes": {"result": "success"},
            "preflight": {"result": "success"},
            "fast-gate": {"result": "success"},
            "dependencies": {"result": "skipped"},
            "workspace": {"result": "skipped"},
        }
        proc = subprocess.run(
            ["php", str(ROOT / "tools/tests/ci-gate.php")],
            env={"PATH": "/usr/bin:/bin", "NEEDS": json.dumps(needs), "REQUIRED": json.dumps(req), "IMPACT_ANY": "false"},
            capture_output=True,
            text=True,
        )
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)


if __name__ == "__main__":
    unittest.main(verbosity=2)
