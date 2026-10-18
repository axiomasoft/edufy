#!/usr/bin/env python3
"""Historical design checks on a pinned local snapshot; no current architecture acceptance."""

import argparse
import hashlib
import json
import re
import tarfile
import tempfile
from pathlib import Path, PurePosixPath

FIXTURE = Path(__file__).resolve().parent / "fixtures" / "legacy-readiness"


def relative_path(value):
    if not isinstance(value, str) or not value:
        raise ValueError("snapshot path must be a nonempty relative path")
    p = PurePosixPath(value)
    if p.is_absolute() or ".." in p.parts or str(p) != value:
        raise ValueError(f"unsafe snapshot path: {value}")
    return p


def snapshot_metadata(directory):
    metadata = json.loads((directory / "sources.json").read_text())
    if metadata["schema"] != "legacy-readiness-snapshot/v1":
        raise ValueError("unsupported snapshot metadata")
    relative_path(metadata["logical_plan_root"])
    files = metadata["files"]
    names = [str(relative_path(f["path"])) for f in files]
    if not names or len(names) != len(set(names)):
        raise ValueError("empty or duplicate snapshot files")
    for f in files:
        if not re.fullmatch(r"[a-f0-9]{64}", f["sha256"]):
            raise ValueError("invalid snapshot source digest")
    return metadata


def extract_snapshot(destination, metadata):
    archive = FIXTURE / "inputs.tar"
    if hashlib.sha256(archive.read_bytes()).hexdigest() != metadata["archive_sha256"]:
        raise ValueError("snapshot archive digest mismatch")
    expected = {f["path"]: f["sha256"] for f in metadata["files"]}
    with tarfile.open(archive, "r:") as tar:
        members = tar.getmembers()
        names = [m.name for m in members]
        if len(names) != len(set(names)) or set(names) != set(expected):
            raise ValueError("snapshot archive file set mismatch")
        for member in members:
            relative_path(member.name)
            if not member.isfile():
                raise ValueError("snapshot must contain regular files only")
            data = tar.extractfile(member).read()
            if hashlib.sha256(data).hexdigest() != expected[member.name]:
                raise ValueError(f"snapshot source digest mismatch: {member.name}")
            target = destination / member.name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)


def verify_root(directory, metadata):
    root = directory.resolve()
    for entry in metadata["files"]:
        target = root / entry["path"]
        if not target.is_file() or not target.resolve().is_relative_to(root):
            raise ValueError(f"absent or unsafe snapshot input: {entry['path']}")
    return root


def evaluate(ROOT, plan_relative):
    PLAN = ROOT / plan_relative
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
                    rf"(?:{re.escape(plan_relative)}/)?phases/(P(\d+))/P\2\.\d+\.md", raw)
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

    return {"items_total": len(cards), "remaining_specs_checked": checked,
                      "required_paths_checked": paths_checked, "modules_checked": len(modules),
                      "ownership_regressions": len(expected), "deferred_external_inputs": sorted(deferred),
                      "errors": errors}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--snapshot-root", type=Path,
                        help="explicit extracted legacy fixture root with sources.json; structural checks allow edits")
    args = parser.parse_args()
    try:
        if args.snapshot_root is not None:
            metadata = snapshot_metadata(args.snapshot_root)
            result = evaluate(verify_root(args.snapshot_root, metadata), metadata["logical_plan_root"])
        else:
            metadata = snapshot_metadata(FIXTURE)
            with tempfile.TemporaryDirectory(prefix="edufy-legacy-readiness-") as temp:
                directory = Path(temp)
                extract_snapshot(directory, metadata)
                result = evaluate(verify_root(directory, metadata), metadata["logical_plan_root"])
    except (OSError, ValueError, KeyError, TypeError, AttributeError, tarfile.TarError) as exc:
        result = {"items_total": 0, "remaining_specs_checked": 0, "required_paths_checked": 0,
                  "modules_checked": 0, "ownership_regressions": 0,
                  "deferred_external_inputs": [], "errors": [f"invalid legacy snapshot: {exc}"]}
    print(json.dumps(result, ensure_ascii=False, indent=2))
    return bool(result["errors"])


if __name__ == "__main__":
    raise SystemExit(main())
