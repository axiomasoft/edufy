#!/usr/bin/env python3
"""Static evidence for the hybrid design. No Laravel bootstrap or database access.

Run from any directory. Writes only sibling inventory.json. This is a textual
inventory, not an AST call graph, runtime discovery, or a test result.
"""
import collections
import hashlib
import json
from pathlib import Path
import re
import subprocess

ROOT = Path(__file__).resolve().parents[3]
OUT = Path(__file__).with_name("inventory.json")
MAP = ROOT / "docs/03_Dev/design/19_MODULE_MAP.md"
registry = json.loads(re.search(r"^```json\n(.*?)^```", MAP.read_text(), re.M | re.S)[1])
names = {m["name"] for m in registry["modules"]}
edges = collections.Counter()
foreign = []
modules = []
hashes = {}

def fingerprint(path):
    relative = str(path.relative_to(ROOT))
    hashes[relative] = hashlib.sha256(path.read_bytes()).hexdigest()

for module in sorted(registry["modules"], key=lambda m: m["name"]):
    name = module["name"]
    directory = ROOT / "Modules" / name
    sources = sorted((directory / "src").rglob("*.php"))
    queued, named_jobs = [], []
    for path in sources:
        fingerprint(path)
        text = path.read_text()
        relative = str(path.relative_to(ROOT))
        if "ShouldQueue" in text:
            queued.append(relative)
        if path.stem.endswith("Job"):
            named_jobs.append(relative)
        for match in re.finditer(r"^use ([^;\n]+);", text, re.M):
            imported = match[1]
            target = imported.split("\\")[0]
            if target not in names or target == name:
                continue
            kind = "contract" if "\\Contracts\\" in imported else "internal"
            edges[(name, target, kind)] += 1
            if kind == "internal":
                foreign.append({"file": relative, "line": text.count("\n", 0, match.start()) + 1,
                                "import": imported, "consumer": name, "owner": target})
    migrations = sorted((directory / "database/migrations").glob("*.php"))
    for path in migrations:
        fingerprint(path)
    events = directory / "resources/events-registry.json"
    if events.is_file():
        fingerprint(events)
    modules.append({"name": name, "declared_dependencies": module["depends_on"],
                    "source_files": len(sources), "migration_files": len(migrations),
                    "route_files": [str(p.relative_to(ROOT)) for p in sorted(directory.rglob("*routes*.php"))],
                    "files_mentioning_ShouldQueue": queued, "files_named_Job": named_jobs,
                    "owns_tables": module["owns_tables"], "owns_prefixes": module["owns_prefixes"],
                    "not_owned": module["not_owned"]})

for relative in ["audits/2026-10-08-audit-1.md", "bootstrap/providers.php", "bootstrap/app.php",
                 "compose.prod.yaml", "docker/php/Dockerfile", "docker/build-application.py",
                 "composer.json", "composer.lock", "config/az-guard.php", "config/queue.php",
                 "config/session.php", "routes/console.php", "deptrac.yaml",
                 "tests/Fixtures/Arch/module-boundary-exceptions.php",
                 "docs/03_Dev/design/19_MODULE_MAP.md",
                 "docs/03_Dev/design/contracts/domain-events-v1.md"]:
    fingerprint(ROOT / relative)

tracked_status = subprocess.check_output(["git", "status", "--porcelain=v1", "-z"], cwd=ROOT)
statuses = collections.Counter(entry[:2].decode() for entry in tracked_status.split(b"\0") if len(entry) >= 3)
snapshot_digest = hashlib.sha256(json.dumps(hashes, sort_keys=True).encode()).hexdigest()
lock = json.loads((ROOT / "composer.lock").read_text())
result = {
    "captured_on": "2026-10-08", "method": "Static textual scan of current worktree, including uncommitted changes",
    "git_head": subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip(),
    "git_status_counts": dict(statuses), "input_digest_sha256": snapshot_digest,
    "framework_lock_version": next(p["version"] for p in lock["packages"] if p["name"] == "laravel/framework"),
    "module_count": len(modules), "module_source_files": sum(m["source_files"] for m in modules),
    "module_migration_files": sum(m["migration_files"] for m in modules),
    "modules": modules,
    "import_edges": [{"consumer": a, "owner": b, "kind": k, "occurrences": n}
                     for (a, b, k), n in sorted(edges.items())],
    "foreign_internal_imports": foreign,
    "input_sha256": hashes,
    "limits": ["Imports are textual observations, not call edges or architecture violations.",
               "Dynamic/FQN references, raw SQL, provider auto-discovery and package migrations require separate checks.",
               "ShouldQueue mentions and Job filenames are discovery candidates, not proof of dispatch.",
               "Tests, load, deployed schema and effective database privileges were not executed/inspected."]
}
OUT.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n")
print(json.dumps({k: result[k] for k in ["git_head", "input_digest_sha256", "module_count", "module_source_files", "module_migration_files"]}, ensure_ascii=False))
