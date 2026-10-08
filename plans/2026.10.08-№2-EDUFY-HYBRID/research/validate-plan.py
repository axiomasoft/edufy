#!/usr/bin/env python3
"""Check design artifacts only; never boots Laravel or connects to a database."""
import collections
import hashlib
import json
from pathlib import Path
import re

PLAN = Path(__file__).resolve().parents[1]
ROOT = PLAN.parents[1]
inventory = json.loads((PLAN / "research/inventory.json").read_text())
catalog = json.loads((PLAN / "service-catalog.json").read_text())
foundation = json.loads((PLAN / "research/foundation-map.json").read_text())
errors = []

def check(condition, message):
    if not condition:
        errors.append(message)

profiles = catalog["profiles"]
modules = [module for profile in profiles for module in profile["modules"]]
owners = {module: profile["id"] for profile in profiles for module in profile["modules"]}
check(len(profiles) == len({p["id"] for p in profiles}) == 15, "Profile coverage/uniqueness")
check(len(modules) == len(set(modules)) == 21, "Module ownership uniqueness")
check(set(modules) == {m["name"] for m in inventory["modules"]}, "Module coverage vs inventory")
check("core" not in {p["id"] for p in profiles}, "Unexpected core runtime")
check(all(p["structure_status"] == "planned" for p in profiles), "Unproved readiness claim")

expected_declared = {(m["name"], owner) for m in inventory["modules"] for owner in m["declared_dependencies"]}
actual_declared = {(e["consumer_module"], e["provider_module"]) for e in catalog["declared_module_edges"]}
check(expected_declared == actual_declared and len(actual_declared) == 99, "Declared edge coverage")
expected_imports = {(e["consumer"], e["owner"], e["kind"], e["occurrences"]) for e in inventory["import_edges"]}
actual_imports = {(e["consumer_module"], e["provider_module"], e["import_kind"], e["occurrences"]) for e in catalog["observed_import_edges"]}
check(expected_imports == actual_imports, "Observed import coverage")
for edge in catalog["declared_module_edges"] + catalog["observed_import_edges"]:
    check(edge["consumer_service"] == owners[edge["consumer_module"]], "Consumer owner mismatch")
    check(edge["provider_service"] == owners[edge["provider_module"]], "Provider owner mismatch")

steps = []
for path in PLAN.glob("waves/*.md"):
    for chunk in re.split(r"(?=^## [ABCD]\d+ )", path.read_text(), flags=re.M)[1:]:
        step = re.match(r"## ([ABCD]\d+) ", chunk)[1]
        steps.append(step)
        for marker in ["**Владел", "**Завис", "**Готово:", "**Проверка:", "**Откат:"]:
            check(marker in chunk, f"{step}: missing {marker}")
expected_steps = {f"{wave}{i}" for wave, count in [("A", 5), ("B", 5), ("C", 6), ("D", 4)] for i in range(1, count + 1)}
check(len(steps) == len(set(steps)) == 20 and set(steps) == expected_steps, "Step coverage")
for profile in profiles:
    check(profile["foundation_slice"] in steps and profile["behavior_slice"] in steps, "Profile slice reference")

old_root = ROOT / "plans/2026.09.23-№1-EDUFY-FOUNDATION"
old_items = {p.stem: json.loads(p.read_text())["status"] for p in old_root.glob("phases/P*/P*.json")}
check(len(foundation) == len(old_items) == 33, "FOUNDATION item count")
check({r["foundation_item"]: r["historical_status"] for r in foundation} == old_items, "FOUNDATION historical states")
for record in foundation:
    check(bool(record["target_slices"]) and set(record["target_slices"]) <= set(steps), "FOUNDATION target slice")
audit_sections = [int(x) for x in re.findall(r"^\| (\d+)\. ", (PLAN / "evidence.md").read_text(), re.M)]
check(audit_sections == list(range(1, 28)), "Original audit coverage")

documents = sorted(PLAN.rglob("*.md")) + [ROOT / "plans/ACTIVE.md"]
local_links = 0
for path in documents:
    source = path.read_text()
    check(len(re.findall(r"^```", source, re.M)) % 2 == 0, f"Unclosed fence: {path.name}")
    check(all(line == line.rstrip() for line in source.splitlines()), f"Trailing whitespace: {path.name}")
    for target in re.findall(r"\[[^\]\n]+\]\(([^)]+)\)", source):
        if re.match(r"^[a-z]+://|^#", target):
            continue
        local_links += 1
        check((path.parent / target.split("#")[0]).exists(), f"Missing link {path.name}: {target}")

changed_inputs = [relative for relative, digest in inventory["input_sha256"].items()
                  if not (ROOT / relative).is_file() or hashlib.sha256((ROOT / relative).read_bytes()).hexdigest() != digest]
check(not changed_inputs, "Source inventory has changed: " + ", ".join(changed_inputs[:10]))
for name in ["perplexity-shared-db.txt", "perplexity-delivery.txt", "perplexity-prelaunch.txt", "perplexity-atomicity.txt", "perplexity-adversarial.txt"]:
    check((PLAN / "research" / name).stat().st_size > 100, "Missing research answer " + name)

result = {
    "status": "PASS" if not errors else "FAIL",
    "scope": "Design/document consistency only; no application correctness or runtime readiness claim",
    "plan_revision": 2,
    "counts": {"profiles": len(profiles), "modules": len(modules), "implementation_slices": len(steps),
               "declared_edges": len(actual_declared), "import_edge_groups": len(actual_imports),
               "foundation_items": len(foundation), "audit_sections": len(audit_sections),
               "markdown_files_including_ACTIVE": len(documents), "local_links": local_links,
               "unchanged_source_inputs": len(inventory["input_sha256"]) - len(changed_inputs)},
    "foundation_historical_statuses": dict(collections.Counter(r["historical_status"] for r in foundation)),
    "not_run": ["Edufy application tests/bootstrap", "Edufy target migrations/roles", "Edufy integration/concurrency/fault tests", "load", "build/deployment"],
    "separate_mechanism_lab_results": ["research/verification/bootstrap-php85.json", "research/verification/postgres-results.json"],
    "errors": errors,
    "document_sha256": {str(p.relative_to(ROOT)): hashlib.sha256(p.read_bytes()).hexdigest() for p in documents},
}
(PLAN / "research/validation.json").write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n")
print(json.dumps({k: result[k] for k in ["status", "scope", "counts", "errors"]}, ensure_ascii=False))
raise SystemExit(bool(errors))
