#!/usr/bin/env python3
"""Unified Edufy CI planner and gate evaluator (inspired by agelto's plan.py).

Subcommands:
  plan   Runs `php tools/bin/impact`, computes the exact minimal required job set, writes plan.json & $GITHUB_OUTPUT.
  fast   Validates the fast-gate prerequisite jobs (changes, preflight, dependencies, workspace).
  gate   Validates the full CI gate against the planned required job set and writes a Markdown summary.
"""

from __future__ import annotations

import json
import os
import re
import subprocess
import sys
from pathlib import Path
from typing import Any

FAST_JOBS = {"changes", "preflight", "dependencies", "workspace"}
ALL_OPTIONAL_JOBS = {
    "dependencies",
    "workspace",
    "lint",
    "phpstan",
    "arch-quality",
    "contracts",
    "schema-squawk",
    "db-clean-install",
    "test-contours",
    "isolation",
    "service-suites",
    "ci-negatives",
    "docker-security",
}


def route(
    event: str,
    scope: str | None,
    paths: set[str] | None,
    services: list[str],
    *,
    full_impact: bool = False,
) -> dict[str, Any]:
    if event not in {"pull_request", "merge_group", "push", "workflow_dispatch"}:
        raise ValueError(f"Unknown event: {event}")

    is_full = event != "pull_request" or full_impact or paths is None or (event == "workflow_dispatch" and scope == "full")
    paths_set = set(paths or ())

    def touches(*prefixes: str) -> bool:
        return any(p.startswith(prefixes) for p in paths_set)

    shell_touched = any(p.endswith(".sh") for p in paths_set)
    migrations_touched = any(
        p == ".squawk.toml"
        or p == "tools/ci/squawk-migrations.sh"
        or ("/migrations/" in p and p.endswith(".php"))
        for p in paths_set
    )
    docker_touched = touches("docker/", "compose") or ".dockerignore" in paths_set or ".github/workflows/" in " ".join(paths_set)
    docs_only = (
        not is_full
        and bool(paths_set)
        and not services
        and all(
            p.startswith(("docs/", "plans/", ".ai/guidelines/"))
            or (p.endswith(".md") and "/" not in p)
            or (p.startswith("contracts/") and p.endswith(".md") and p.count("/") == 1)
            for p in paths_set
        )
    )
    shell_only = (
        not is_full
        and bool(paths_set)
        and shell_touched
        and all(p.endswith(".sh") for p in paths_set)
    )

    jobs = {"changes", "preflight", "fast-gate"}
    if docs_only:
        return {
            "jobs": sorted(jobs),
            "full": False,
            "docs_only": True,
            "migrations": [],
        }

    jobs.add("dependencies")
    if shell_touched or is_full:
        jobs.add("lint")
    if shell_only and not docker_touched and not migrations_touched:
        return {
            "jobs": sorted(jobs),
            "full": False,
            "docs_only": False,
            "migrations": [],
        }

    jobs.update({
        "workspace",
        "lint",
        "phpstan",
        "arch-quality",
        "contracts",
        "test-contours",
        "ci-negatives",
    })
    if services or is_full:
        jobs.update({"isolation", "service-suites"})
    if is_full or migrations_touched or touches("architecture/manifests/data-ownership.json", "tools/bin/db", "tools/tests/db-clean-install.sh"):
        jobs.add("db-clean-install")
    if migrations_touched or is_full:
        jobs.add("schema-squawk")
    if docker_touched or is_full:
        jobs.add("docker-security")

    migrations = sorted(p for p in paths_set if "/migrations/" in p and p.endswith(".php"))
    return {
        "jobs": sorted(jobs),
        "full": is_full,
        "docs_only": False,
        "migrations": migrations,
    }


def changed_paths(base: str | None) -> list[str] | None:
    if not base or base == "0" * 40:
        return None
    if not re.fullmatch(r"[0-9a-f]{40}", base):
        raise ValueError(f"Invalid base SHA: {base}")
    if subprocess.run(["git", "cat-file", "-e", f"{base}^{{commit}}"], capture_output=True).returncode != 0:
        return None
    raw = subprocess.check_output(["git", "-c", "core.quotepath=off", "diff", "--name-only", "--no-renames", "-z", base, "HEAD"])
    return sorted(p for p in raw.decode().split("\0") if p)


def run_impact(base: str | None, temp_dir: Path) -> dict[str, Any]:
    out_file = temp_dir / "impact.json"
    cmd = ["php", "tools/bin/impact"]
    if base:
        cmd.extend([base, "HEAD"])
    else:
        cmd.append("--full")
    cmd.extend(["--out", str(out_file)])
    subprocess.run(cmd, check=True, stdout=subprocess.DEVNULL)
    return json.loads(out_file.read_text())


def cmd_plan() -> int:
    event = os.environ["GITHUB_EVENT_NAME"]
    scope = os.environ.get("SCOPE") or None
    base = os.environ.get("BASE_SHA") or None
    temp_dir = Path(os.environ.get("RUNNER_TEMP", "/tmp"))
    temp_dir.mkdir(parents=True, exist_ok=True)

    paths = changed_paths(base) if event == "pull_request" else None
    if event == "pull_request" and paths is None:
        print("Comparison base SHA unavailable for pull_request", file=sys.stderr)
        return 1

    impact = run_impact(base if paths is not None else None, temp_dir)
    services = list(impact.get("services", []))
    image_services = list(impact.get("image_services", []))
    full_impact = bool(impact.get("full", False))
    routed = route(event, scope, set(paths) if paths is not None else None, services, full_impact=full_impact)

    plan_doc = {
        **routed,
        "event": event,
        "scope": scope,
        "base": base or "",
        "sha": os.environ.get("GITHUB_SHA", ""),
        "services": services,
        "image_services": image_services,
        "any": len(services) > 0,
        "php_files": impact.get("php_files", []),
    }
    (temp_dir / "plan.json").write_text(json.dumps(plan_doc, indent=2) + "\n")
    print(json.dumps(plan_doc, indent=2))

    gh_out = os.environ.get("GITHUB_OUTPUT")
    if gh_out:
        with open(gh_out, "a", encoding="utf-8") as fh:
            for key in ("jobs", "services", "image_services", "migrations", "php_files"):
                fh.write(f"{key}={json.dumps(plan_doc[key], separators=(',', ':'))}\n")
            fh.write(f"full={'true' if plan_doc['full'] else 'false'}\n")
            fh.write(f"any={'true' if plan_doc['any'] else 'false'}\n")
            fh.write(f"base={plan_doc['base']}\n")
    return 0


def evaluate(required: list[str], statuses: dict[str, str], *, fast: bool = False) -> list[str]:
    req = set(required)
    if not {"changes", "preflight", "fast-gate"} <= req:
        return ["incomplete CI plan: missing changes, preflight, or fast-gate"]
    check_set = (req & FAST_JOBS) if fast else (req - {"ci-gate"})
    failures: list[str] = []
    for name in sorted(check_set):
        st = statuses.get(name)
        if st != "success":
            failures.append(f"{name}: {st or 'missing'} (required)")
    if not fast:
        for name, st in sorted(statuses.items()):
            if st not in {"success", "skipped"}:
                msg = f"{name}: {st}"
                if msg not in failures and f"{name}: {st} (required)" not in failures:
                    failures.append(msg)
            elif st == "success" and name not in req and name not in {"fast-gate"}:
                failures.append(f"{name}: ran unexpectedly outside plan")
    return failures


def cmd_gate(*, fast: bool) -> int:
    results = json.loads(os.environ.get("RESULTS", "{}"))
    required = json.loads(os.environ.get("REQUIRED", "[]"))
    statuses = {name: str(info.get("result", "missing")) for name, info in results.items()}
    failures = evaluate(required, statuses, fast=fast)

    summary_path = os.environ.get("GITHUB_STEP_SUMMARY")
    if summary_path:
        label = "fast-gate" if fast else "ci-gate"
        lines = [
            f"### {label} · `{os.environ.get('GITHUB_SHA', '')[:12]}`",
            "",
            "| Job | Required | Result |",
            "| --- | --- | --- |",
        ]
        for name in sorted(set(statuses) | set(required)):
            is_req = name in required
            lines.append(f"| `{name}` | {'yes' if is_req else 'no'} | `{statuses.get(name, 'missing')}` |")
        with open(summary_path, "a", encoding="utf-8") as fh:
            fh.write("\n".join(lines) + "\n\n")

    if failures:
        print("CI gate FAILED:\n  " + "\n  ".join(failures), file=sys.stderr)
        return 1
    print(f"{'fast-gate' if fast else 'ci-gate'}: OK ({len(required)} planned jobs)")
    return 0


def main() -> int:
    args = sys.argv[1:]
    if args == ["plan"]:
        return cmd_plan()
    if args == ["fast"]:
        return cmd_gate(fast=True)
    if args == ["gate"]:
        return cmd_gate(fast=False)
    print("Usage: plan.py <plan|fast|gate>", file=sys.stderr)
    return 64


if __name__ == "__main__":
    raise SystemExit(main())
