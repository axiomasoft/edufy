#!/usr/bin/env python3
"""Read-only structural checks for EDUFY-BUILD's remaining design; no DB access."""

import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLAN = ROOT / "plans/2026.08.06-EDUFY-BUILD"
errors = []
deferred = set()
checked = 0
paths_checked = 0


def require(condition, message):
    if not condition:
        errors.append(message)


def field(text, name):
    match = re.search(r"\*\*" + re.escape(name) + r":\*\*([\s\S]*?)(?=\n\*\*|\Z)", text)
    return match.group(1) if match else ""


plan_text = (PLAN / "plan.md").read_text()
routed = re.findall(r"^\| [^|]+ \| (P\d+\.\d+) \|", plan_text, re.M)
cards = sorted((PLAN / "phases").glob("P*/P*.*.md"))
cards = [p for p in cards if re.fullmatch(r"P\d+\.\d+\.md", p.name)]
require(len(routed) == len(set(routed)) == len(cards), "Routing must cover each item exactly once")
require(set(routed) == {p.stem for p in cards}, "Routing/item IDs differ")

for card in cards:
    if card.parent.name == "P0" or card.stem == "P1.1":
        continue  # Preserve completed historical inputs, including moved source paths.
    checked += 1
    text = card.read_text()
    for name in ("Intent", "Why", "Scope Included", "Scope Excluded", "Inputs", "Files",
                 "Required Reads", "Implementation Rules", "Code Guidance", "Validation", "Deliverables"):
        require(bool(field(text, name).strip()), f"{card.stem}: empty {name}")
    require(not re.search(r"<владелец[^>]*>", field(text, "Files")), f"{card.stem}: unresolved owner in Files")
    require(not re.search(r"<(?:эпизод|носители|модели)[^>]*>", field(text, "Files")),
            f"{card.stem}: unresolved schema producer in Files")
    for name in ("Inputs", "Required Reads"):
        for raw in re.findall(r"`([^`]+)`", field(text, name)):
            predecessor = re.fullmatch(
                r"(?:plans/2026\.08\.06-EDUFY-BUILD/)?phases/(P(\d+))/P\2\.\d+\.md", raw)
            if predecessor:
                require(int(predecessor.group(2)) >= int(card.parent.name[1:]),
                        f"{card.stem}: {name} reads predecessor spec that will be terminal: {raw}")
    for raw in re.findall(r"`([^`]+)`", field(text, "Required Reads")):
        path = re.sub(r"\s*\n\s*", " ", raw).strip()
        path = path.replace("/ ", "/")
        if not re.search(r"\.(?:md|json|ya?ml|php|sh)$", path) or "/" not in path:
            continue
        if card.stem == "P10.9" and path == "config/chatom.php":
            deferred.add("P10.9: donor config/chatom.php requires admitted/pinned Chatom (OQ-26)")
            continue
        paths_checked += 1
        require((ROOT / path).is_file() or (PLAN / path).is_file(), f"{card.stem}: missing read {path}")

map_text = (ROOT / "docs/03_Dev/design/19_MODULE_MAP.md").read_text()
registry = json.loads(re.search(r"```json\n([\s\S]*?)```", map_text).group(1))
modules = registry["modules"]
names = [m["name"] for m in modules]
require(len(names) == len(set(names)) == 21, "Module names must be unique (21)")
require(len({m["module_short"] for m in modules}) == 21, "module_short collision")
for index, module in enumerate(modules):
    for dependency in module["depends_on"]:
        require(dependency in names[:index], f"DAG/order: {module['name']} -> {dependency}")


def owners(table):
    return [m["name"] for m in modules if table in m["owns_tables"] or
            (table not in m["not_owned"] and any(table.startswith(p) for p in m["owns_prefixes"]))]


# Regression set: omissions and ambiguous prefix ownership found in ER-03/ER-07.
expected = {
    "set_scope_levels": "Platform", "audit_log": "Platform",
    "domain_event_outbox": "Platform", "domain_event_inbox": "Platform",
    "edu_disciplines": "SchoolOrg", "idt_class_subjects": "SchoolOrg",
    "org_school_types": "SchoolOrg", "org_school_networks": "SchoolOrg",
    "org_school_events": "SchoolOrg", "org_school_event_participants": "SchoolOrg",
    "org_class_transfers": "Contingent", "idt_student_expulsions": "Contingent",
    "idt_enrollment_orders": "Contingent", "idt_education_documents": "Contingent",
    "org_club_staff_verifications": "Clubs", "ai_task_slots": "AiCore",
    "ai_lesson_summaries": "AiCore", "ai_recommendations": "AiCore",
    "jrn_absence_episodes": "Journal", "jrn_academic_debts": "Journal",
    "jrn_academic_debt_attempts": "Journal", "jrn_gia_admissions": "Journal",
    "jrn_gia_results": "Journal",
}
for table, owner in expected.items():
    require(owners(table) == [owner], f"Ownership: {table}: {owners(table)} != {[owner]}")

for table, producer in {
    "set_scope_levels": "P1.4", "audit_log": "P1.4",
    "domain_event_outbox": "P1.5", "domain_event_inbox": "P1.5",
    "org_school_types": "P2.1", "org_school_networks": "P2.1",
    "org_school_events": "P2.2", "org_school_event_participants": "P2.2",
    "jrn_absence_episodes": "P4.4", "idt_enrollment_orders": "P6.2",
    "idt_education_documents": "P6.2", "jrn_academic_debts": "P6.2",
    "jrn_academic_debt_attempts": "P6.2", "jrn_gia_admissions": "P6.2",
    "jrn_gia_results": "P6.2",
}.items():
    spec = (PLAN / "phases" / producer.split(".")[0] / f"{producer}.md").read_text()
    require(f"create_{table}_table.php" in field(spec, "Files"), f"{producer}: no migration File for {table}")

print(json.dumps({"items_total": len(cards), "remaining_specs_checked": checked,
                  "required_paths_checked": paths_checked, "modules_checked": len(modules),
                  "ownership_regressions": len(expected), "deferred_external_inputs": sorted(deferred),
                  "errors": errors}, ensure_ascii=False, indent=2))
raise SystemExit(bool(errors))
