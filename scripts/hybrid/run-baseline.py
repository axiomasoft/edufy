#!/usr/bin/env python3
"""A1 disposable legacy evidence; all application tests use test-resource-run.sh."""

import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tarfile
import time
import xml.etree.ElementTree as ET


ROOT = Path(__file__).resolve().parents[2]
REVISION = "94bae3c5a1955a993d90527686206cadb0d3e3ac"
ARTIFACTS = ROOT / "plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A1/baseline"
COMPOSITION_INPUTS = [
    "bootstrap/app.php", "bootstrap/providers.php", "composer.json", "composer.lock",
    "phpunit.xml", "tests/bootstrap.php", "tests/Pest.php", "tests/TestCase.php",
]
BATCHES = {
    "resource": ["tests/Feature/Infrastructure/TestResourceIsolationTest.php"],
    "identity": ["tests/Feature/Identity/CanonicalAccountTest.php",
                 "tests/Feature/Identity/CanonicalAccountConcurrencyTest.php"],
    "files": ["tests/Feature/Files/FilesTest.php", "tests/Feature/Files/Invariants/FilesDetectorsTest.php"],
    "education": ["tests/Feature/Contingent/EnrollmentOrderContractTest.php",
                  "tests/Feature/Contingent/Transfer/TransferProcessTest.php",
                  "tests/Integration/Contingent/TransferRaceTest.php"],
    "government": ["tests/Feature/Government/Invariants/Inv83JurisdictionHistoryTest.php",
                   "tests/Feature/Government/SchoolJurisdictionTest.php",
                   "tests/Feature/Government/MinistryVettingTest.php"],
    "journal": ["tests/Feature/Journal/FinalizedStatementTest.php"],
    "commerce": ["tests/Feature/Billing/Gate/CreditGateTest.php",
                 "tests/Feature/Marketplace/AuthorPayoutTest.php",
                 "tests/Feature/Marketplace/AuthorPayoutConcurrencyTest.php"],
    "delivery": ["tests/Feature/AiCore/Lifecycle/AiTaskOutboxTest.php",
                 "tests/Feature/Messenger/BridgeInboxTest.php",
                 "tests/Feature/Invariants/Communications/Inv25_PrescreenBeforePersistTest.php",
                 "tests/Feature/Moderation/PrescreenMappingTest.php"],
    "module-discovery": ["tests/Arch/ModuleRegistryConsistencyTest.php"],
}


def digest(path):
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def tree_digest(root):
    return hashlib.sha256("\n".join(
        str(p.relative_to(root)) + " " + digest(p)
        for p in sorted(root.rglob("*")) if p.is_file()
    ).encode()).hexdigest()


def output(command, env=None):
    return subprocess.check_output(command, cwd=ROOT, env=env, text=True).strip()


def ensure_root():
    if Path.cwd().resolve() != ROOT or output(["git", "rev-parse", "--show-toplevel"]) != str(ROOT):
        raise RuntimeError("Run only from the verified Edufy Git root")


def context(run_id):
    if not re.fullmatch(r"[a-z][a-z0-9_]{0,31}", run_id):
        raise RuntimeError("Invalid TEST_RUN_ID")
    base = ROOT / "storage/framework/testing/baselines" / run_id
    run_root = ROOT / "storage/framework/testing/runs" / run_id
    # Resolve each ancestor before allowing bind mounts or extraction.
    for path in (base, run_root, ROOT / "vendor"):
        if path.resolve() != path:
            raise RuntimeError(f"Symlinked resource path: {path}")
    env = os.environ.copy()
    env.update({
        "TEST_RUN_ID": run_id, "TEST_RESOURCE_COMPOSE": "docker/compose.baseline.yaml",
        "TEST_RESOURCE_PROJECT": "edufy-a1-" + run_id.replace("_", "-"),
        "EDUFY_BASELINE_SOURCE": str(base / "source"), "EDUFY_BASELINE_VENDOR": str(ROOT / "vendor"),
        "EDUFY_BASELINE_RUN_ROOT": str(run_root), "EDUFY_BASELINE_UID": str(os.getuid()),
        "EDUFY_BASELINE_GID": str(os.getgid()),
    })
    compose = ["docker", "compose", "--project-directory", str(ROOT), "--env-file", "/dev/null",
               "-f", str(ROOT / env["TEST_RESOURCE_COMPOSE"]), "-p", env["TEST_RESOURCE_PROJECT"]]
    return base, run_root, env, compose


def validate_compose(env, compose, require_running=True):
    base, run_root, expected, _ = context(env.get("TEST_RUN_ID", ""))
    for key in ("TEST_RESOURCE_COMPOSE", "TEST_RESOURCE_PROJECT", "EDUFY_BASELINE_SOURCE",
                "EDUFY_BASELINE_VENDOR", "EDUFY_BASELINE_RUN_ROOT", "EDUFY_BASELINE_UID", "EDUFY_BASELINE_GID"):
        if env.get(key) != expected[key]:
            raise RuntimeError(f"Baseline context mismatch: {key}")
    marker = base / ".edufy-baseline"
    if not marker.is_file() or marker.is_symlink() or marker.read_text().strip() != env["TEST_RUN_ID"]:
        raise RuntimeError("Unowned baseline snapshot")
    cfg = json.loads(output(compose + ["config", "--format", "json"], env))
    if set(cfg["services"]) != {"app", "pgsql"} or cfg.get("volumes"):
        raise RuntimeError("Baseline Compose must have exactly app/pgsql and no persistent volumes")
    labels = {"net.edufy.purpose": "a1-legacy-baseline", "net.edufy.test-run": env["TEST_RUN_ID"]}
    for name, service in cfg["services"].items():
        if any(service.get(k) for k in ("ports", "privileged", "network_mode", "extra_hosts", "build", "env_file")):
            raise RuntimeError(f"Unsafe baseline service: {name}")
        if service.get("labels") != labels or set(service.get("networks", {})) != {"isolated"}:
            raise RuntimeError("Wrong resource labels/networks")
    network = cfg["networks"]["isolated"]
    if set(cfg["networks"]) != {"isolated"} or network.get("internal") is not True or network.get("external"):
        raise RuntimeError("Baseline network must be internal and owned")
    pg = cfg["services"]["pgsql"]
    if pg.get("image") != "pgvector/pgvector:pg16" or pg.get("volumes") or not pg.get("tmpfs"):
        raise RuntimeError("PostgreSQL must use disposable tmpfs")
    app = cfg["services"]["app"]
    expected_mounts = {
        "/var/www/html": (str(base / "source"), True),
        "/var/www/html/vendor": (str(ROOT / "vendor"), True),
        "/var/www/html/storage/framework/testing/runs/" + env["TEST_RUN_ID"]: (str(run_root), False),
    }
    mounts = app.get("volumes", [])
    if len(mounts) != len(expected_mounts) or any(
        m.get("type") != "bind" or expected_mounts.get(m["target"]) != (m["source"], m.get("read_only", False))
        for m in mounts
    ):
        raise RuntimeError("Baseline mounts must be snapshot/vendor and only run-owned storage writable")
    if app.get("image") != "edufy/dev:p24-check":
        raise RuntimeError("Unexpected PHP image")
    for key, value in {"TEST_LEGACY_COMPOSITION": "a1-legacy-all-providers", "DB_HOST": "pgsql",
                       "DB_PORT": "5432", "DB_DATABASE": "edufy_" + env["TEST_RUN_ID"] + "_test",
                       "DB_USERNAME": "edufy_baseline", "MAIL_MAILER": "array", "MESSENGER_DRIVER": "fake",
                       "SOCIAL_DRIVER": "fake", "BILLING_PAYMENT_DRIVER": "fake", "AICORE_LLM_DRIVER": "fake",
                       "AICORE_VOICE_DRIVER": "fake"}.items():
        if app["environment"].get(key) != value:
            raise RuntimeError(f"Unexpected baseline environment: {key}")
    if require_running:
        for service in ("app", "pgsql"):
            container = output(compose + ["ps", "-q", service], env)
            if not container:
                raise RuntimeError(f"Baseline {service} is not running")
            state = json.loads(output(["docker", "inspect", container], env))[0]
            actual_labels = state["Config"]["Labels"]
            for key, value in {**labels, "com.docker.compose.project": env["TEST_RESOURCE_PROJECT"],
                               "com.docker.compose.service": service}.items():
                if actual_labels.get(key) != value:
                    raise RuntimeError("Refusing a container outside the labeled baseline")
            if state["HostConfig"].get("PortBindings") or state["HostConfig"].get("Privileged"):
                raise RuntimeError("Actual container exposes ports or privileges")
            if set(state["NetworkSettings"]["Networks"]) != {network["name"]}:
                raise RuntimeError("Actual container has unexpected network attachments")
            if service == "app":
                actual_mounts = {m["Destination"]: (m["Source"], not m["RW"]) for m in state["Mounts"]}
                if actual_mounts != expected_mounts:
                    raise RuntimeError("Actual app mounts mismatch")
            elif any(m["Type"] != "tmpfs" for m in state["Mounts"]):
                raise RuntimeError("Actual database has a persistent mount")
    return cfg


def logged(command, env, path, timeout=900):
    started = time.monotonic()
    with path.open("w") as log:
        try:
            result = subprocess.run(command, cwd=ROOT, env=env, stdout=log, stderr=subprocess.STDOUT, timeout=timeout)
            code = result.returncode
        except subprocess.TimeoutExpired:
            code = 124
    return {"command": command, "exit_status": code, "duration_seconds": round(time.monotonic() - started, 3),
            "log": str(path.relative_to(ROOT))}


def run(run_id):
    base, run_root, env, compose = context(run_id)
    if base.exists() or run_root.exists() or (ARTIFACTS / run_id).exists():
        raise RuntimeError("Use a fresh run ID; prior evidence/resources are never overwritten")
    base.mkdir(parents=True)
    (base / ".edufy-baseline").write_text(run_id + "\n")
    source = base / "source"
    source.mkdir()
    evidence_dir = ARTIFACTS / run_id
    evidence_dir.mkdir(parents=True)
    archive = subprocess.check_output(["git", "archive", "--format=tar", REVISION], cwd=ROOT)
    (base / "snapshot.tar").write_bytes(archive)
    excluded_links = []
    with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
        # This historical Composer-development link points outside Edufy. Retain
        # it in the archived snapshot but never extract or follow it at runtime.
        members = []
        for member in tar:
            if member.name == ".composer-opt/chatom/packages/core" and member.issym():
                excluded_links.append(member.name)
            else:
                members.append(member)
        tar.extractall(source, members=members, filter="data")
    extracted_tree_sha256 = tree_digest(source)
    supplement = ["tests/Support/TestResourceGuard.php", "scripts/hybrid/baseline-guard-fixtures.php",
                  "scripts/hybrid/baseline-evidence.php"]
    for relative in supplement:
        (source / relative).parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / relative, source / relative)
    # Dotenv's missing-file warning is observable under PHPUnit; provide an
    # empty fixture, never the developer's environment or credentials.
    (source / ".env").write_text("")
    # No .env, package sources, dev storage, or dev bootstrap cache is copied.
    for link in (ROOT / "vendor").rglob("*"):
        if link.is_symlink() and not link.resolve().is_relative_to(ROOT / "vendor"):
            raise RuntimeError(f"Vendor symlink leaves installed Edufy vendor: {link}")
    for autoload in (ROOT / "vendor/composer").glob("autoload_*.php"):
        if re.search(r"(?:/home/|/opt/|\.composer-opt)", autoload.read_text()):
            raise RuntimeError(f"Installed Composer autoload references external package paths: {autoload.name}")
    # Nested bind targets must exist before mounting the snapshot read-only.
    (source / "vendor").mkdir(exist_ok=True)
    (source / "storage/framework/testing/runs" / run_id).mkdir(parents=True, exist_ok=True)
    for relative in ("framework/testing", "framework/cache/data", "framework/sessions", "framework/views",
                     "app/private", "app/public", "app/s3", "logs", "bootstrap", "reports"):
        (run_root / relative).mkdir(parents=True, exist_ok=True)
    (run_root / ".edufy-test-run").write_text(run_id + "\n")
    composition = {"name": "a1-legacy-all-providers", "run_id": run_id, "source_revision": REVISION,
                   "source_archive_sha256": hashlib.sha256(archive).hexdigest(),
                   "extracted_tree_sha256": extracted_tree_sha256,
                   "runtime_tree_sha256": tree_digest(source),
                   "guard_sha256": digest(source / supplement[0]),
                   "inputs": {p: digest(source / p) for p in COMPOSITION_INPUTS}}
    (run_root / ".edufy-legacy-composition.json").write_text(json.dumps(composition, indent=2) + "\n")
    report = {"run_id": run_id, "source": composition, "unextracted_development_links": excluded_links,
              "supplement": {p: digest(ROOT / p) for p in supplement},
              "generated_environment_files": {".env": digest(source / ".env")},
              "tooling": {p: digest(ROOT / p) for p in ("scripts/test-resource-run.sh", "docker/compose.baseline.yaml", "scripts/hybrid/run-baseline.py")},
              "environment": {k: env[k] for k in env if k.startswith(("EDUFY_BASELINE_", "TEST_RESOURCE_"))},
              "images": {}, "steps": [], "batches": {}, "status": "blocked"}
    for name in ("edufy/dev:p24-check", "pgvector/pgvector:pg16"):
        report["images"][name] = output(["docker", "image", "inspect", name, "--format", "{{.Id}}"])
    report["vendor_installed_sha256"] = digest(ROOT / "vendor/composer/installed.json")
    report["vendor_tree_sha256"] = tree_digest(ROOT / "vendor")
    report["external_vendor_symlinks_or_autoload_paths"] = []
    entrypoint = ["bash", "scripts/test-resource-run.sh"]
    started = False
    try:
        cfg = validate_compose(env, compose, require_running=False)
        (evidence_dir / "compose.resolved.json").write_text(json.dumps(cfg, indent=2) + "\n")
        started = True
        step = logged(compose + ["up", "-d", "--wait", "--wait-timeout", "60"], env, evidence_dir / "compose-up.log", 90)
        report["steps"].append(step)
        if step["exit_status"]:
            raise RuntimeError("Disposable Compose startup failed")
        validate_compose(env, compose)
        for mode in ("create", "preflight"):
            step = logged(entrypoint + [mode], env, evidence_dir / (mode + ".log"))
            report["steps"].append(step)
            if step["exit_status"]:
                raise RuntimeError(f"Resource {mode} failed; no tests may run")
        step = logged(compose + ["exec", "-T", "app", "php", "scripts/hybrid/baseline-guard-fixtures.php"], env,
                      evidence_dir / "guard-fixtures.log")
        report["steps"].append(step)
        if step["exit_status"]:
            raise RuntimeError("Guard negative fixtures failed")
        # Actual database identity is captured after the guard and before any test DDL.
        sql = "SELECT current_database(),current_user,session_user,rolcanlogin,pg_get_userbyid(datdba),shobj_description(d.oid,'pg_database'),inet_server_port(),(SELECT count(*) FROM information_schema.tables WHERE table_schema='public') AS public_tables FROM pg_database d JOIN pg_roles r ON r.rolname=session_user WHERE datname=current_database()"
        identity = output(compose + ["exec", "-T", "-e", "PGPASSWORD=disposable-baseline-only", "pgsql", "psql", "-h", "pgsql", "-U", "edufy_baseline",
                                     "-d", "edufy_" + run_id + "_test", "-At", "-c", sql], env)
        report["database_preflight"] = identity
        database = "edufy_" + run_id + "_test"
        pgsql = compose + ["exec", "-T", "pgsql", "psql", "-U", "edufy_baseline", "-d", "postgres", "-v", "ON_ERROR_STOP=1", "-c"]
        output(pgsql + [f'COMMENT ON DATABASE "{database}" IS \'edufy-test-run:wrong-run\''], env)
        try:
            negative = logged(entrypoint + ["preflight"], env, evidence_dir / "negative-db-marker.log")
            negative["expected_rejection"] = negative["exit_status"] != 0 and "ownership marker" in (evidence_dir / "negative-db-marker.log").read_text()
            report["negative_database_marker"] = negative
            if not negative["expected_rejection"]:
                raise RuntimeError("Actual database marker mismatch was not rejected")
        finally:
            output(pgsql + [f'COMMENT ON DATABASE "{database}" IS \'edufy-test-run:{run_id}\''], env)
        restored = logged(entrypoint + ["preflight"], env, evidence_dir / "restored-preflight.log")
        report["steps"].append(restored)
        if restored["exit_status"]:
            raise RuntimeError("Restored database marker failed preflight")
        identity_after = output(compose + ["exec", "-T", "-e", "PGPASSWORD=disposable-baseline-only", "pgsql", "psql", "-h", "pgsql", "-U", "edufy_baseline", "-d", database, "-At", "-c", sql], env)
        report["database_after_negative_preflight"] = identity_after
        if identity_after != identity:
            raise RuntimeError("Negative preflight changed database identity or public table count")
        trace = logged(compose + ["exec", "-T", "app", "php", "scripts/hybrid/baseline-evidence.php", "inspect"], env, evidence_dir / "legacy-composition-trace.json")
        report["composition_trace"] = trace
        if trace["exit_status"]:
            raise RuntimeError("Cannot capture actual legacy provider/migration composition")
        for name, files in BATCHES.items():
            batch = {"files": files, "status": "blocked", "discovered": 0, "executed": 0}
            report["batches"][name] = batch
            prefix = "/var/www/html/storage/framework/testing/runs/" + run_id + "/reports/" + name
            batch["discovery"] = logged(entrypoint + ["test", *files, "--no-tia", "--list-tests-xml=" + prefix + "-discovery.xml"],
                                         env, evidence_dir / (name + "-discovery.log"))
            discovered_xml = run_root / "reports" / (name + "-discovery.xml")
            if discovered_xml.exists():
                batch["discovered"] = sum(1 for node in ET.parse(discovered_xml).iter() if node.tag.split("}")[-1] == "testMethod")
                shutil.copyfile(discovered_xml, evidence_dir / discovered_xml.name)
            if batch["discovery"]["exit_status"] or not batch["discovered"]:
                continue
            batch["execution"] = logged(entrypoint + ["test", *files, "--no-tia", "--log-junit=" + prefix + "-junit.xml", "--log-events-text=" + prefix + "-events.log", "--no-coverage", "--do-not-cache-result", "--order-by=random", "--random-order-seed=20261008"],
                                         env, evidence_dir / (name + ".log"))
            junit = run_root / "reports" / (name + "-junit.xml")
            if junit.exists():
                tree = ET.parse(junit)
                cases = list(tree.iter("testcase"))
                batch["executed"] = len(cases)
                batch["failures"] = sum(len(c.findall("failure")) for c in cases)
                batch["errors"] = sum(len(c.findall("error")) for c in cases)
                batch["skipped"] = sum(len(c.findall("skipped")) for c in cases)
                shutil.copyfile(junit, evidence_dir / junit.name)
            events = run_root / "reports" / (name + "-events.log")
            if events.exists():
                shutil.copyfile(events, evidence_dir / events.name)
                batch["warning_or_risky_events"] = re.findall(r"^.*(?:Warning|Risky).*\(.*$", events.read_text(), re.MULTILINE)
            if junit.exists() and events.exists():
                batch["id_comparison"] = logged(compose + ["exec", "-T", "app", "php", "scripts/hybrid/baseline-evidence.php", "compare", prefix + "-discovery.xml", prefix + "-junit.xml", prefix + "-events.log"], env, evidence_dir / (name + "-ids.json"))
            batch["status"] = "PASS" if (batch["execution"]["exit_status"] == 0
                and batch["executed"] == batch["discovered"] and batch["executed"] > 0
                and batch.get("id_comparison", {}).get("exit_status") == 0
                and batch.get("failures") == 0 and batch.get("errors") == 0 and batch.get("skipped") == 0
                and batch.get("warning_or_risky_events") == []) else "RED"
            (evidence_dir / "report.json").write_text(json.dumps(report, indent=2) + "\n")
            print(name + ": " + batch["status"] + " discovered=" + str(batch["discovered"]) + " executed=" + str(batch["executed"]), flush=True)
        report["status"] = "PASS" if all(b["status"] == "PASS" for b in report["batches"].values()) else "RED"
    except Exception as exception:
        report["blocked_reason"] = str(exception)
        print("BLOCKED: " + str(exception), flush=True)
    finally:
        if started:
            # The project identity is fixed; refuse cleanup if any selected container is unowned.
            containers = output(compose + ["ps", "-aq"], env).split()
            for container in containers:
                labels = json.loads(output(["docker", "inspect", container, "--format", "{{json .Config.Labels}}"], env))
                if labels.get("net.edufy.test-run") != run_id or labels.get("net.edufy.purpose") != "a1-legacy-baseline":
                    raise RuntimeError("Refusing cleanup of an unowned container")
            report["cleanup"] = logged(compose + ["down", "--timeout", "10"], env, evidence_dir / "cleanup.log", 60)
            report["remaining_containers"] = output(["docker", "ps", "-aq", "--filter", "label=net.edufy.test-run=" + run_id], env).split()
            report["remaining_networks"] = output(["docker", "network", "ls", "-q", "--filter", "label=net.edufy.test-run=" + run_id], env).split()
            report["resource_cleanup_status"] = "PASS" if report["cleanup"]["exit_status"] == 0 and not report["remaining_containers"] and not report["remaining_networks"] else "RED"
            if report["resource_cleanup_status"] != "PASS":
                report["status"] = "RED"
        (evidence_dir / "report.json").write_text(json.dumps(report, indent=2) + "\n")
    return 0 if report["status"] == "PASS" else 1


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["run", "validate-compose"])
    parser.add_argument("--run-id", default=os.environ.get("TEST_RUN_ID"))
    args = parser.parse_args()
    ensure_root()
    if args.action == "validate-compose":
        _, _, _, compose_command = context(args.run_id or "")
        validate_compose(os.environ, compose_command)
    else:
        raise SystemExit(run(args.run_id or ""))
