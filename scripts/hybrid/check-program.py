#!/usr/bin/env python3
"""Validate hybrid obligation, requirement-transition and resource-budget inputs.

Pure file checks: no Laravel bootstrap, network, database or resource mutations.
Historical FOUNDATION records are read-only evidence, never rewritten here.
"""

import collections
import hashlib
import json
from pathlib import Path
import subprocess
import sys


ROOT = Path(__file__).resolve().parents[2]
MANIFESTS = ROOT / "architecture/manifests"
PLAN = ROOT / "plans/2026.10.08-№2-EDUFY-HYBRID"
SLICES = {f"{phase}{index}" for phase, count in (("A", 5), ("B", 5), ("C", 6), ("D", 4))
          for index in range(1, count + 1)}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def document(name):
    value = json.loads((MANIFESTS / (name + ".json")).read_text())
    require(value.get("schema_version") == 1, name + ": unsupported schema_version")
    return value


def source_path(relative):
    value = ROOT / relative
    require(not Path(relative).is_absolute() and value.resolve().is_relative_to(ROOT),
            "Source leaves Edufy: " + relative)
    require("insider" not in relative.lower(), "Forbidden project input: " + relative)
    require(value.is_file(), "Missing source: " + relative)
    return value


def check():
    require(Path.cwd().resolve() == ROOT, "Run from Edufy repository root")
    git_root = subprocess.check_output(["git", "rev-parse", "--show-toplevel"], cwd=ROOT, text=True).strip()
    require(git_root == str(ROOT), "Unexpected Git root")
    source = json.loads((PLAN / "research/foundation-map.json").read_text())
    crosswalk = document("foundation-crosswalk")["obligations"]
    by_id = {x["foundation_item"]: x for x in crosswalk}
    require(len(crosswalk) == len(by_id) == len(source) == 33, "FOUNDATION obligation coverage must be 33/33")
    counts = collections.Counter()
    for original in source:
        item = original["foundation_item"]
        require(item in by_id, "Missing obligation: " + item)
        entry = by_id[item]
        for field in ("historical_status", "target_slices", "action"):
            require(entry[field] == original[field], item + ": obligation definition drift: " + field)
        path = source_path(entry["historical_source"])
        contents = path.read_bytes()
        require(hashlib.sha256(contents).hexdigest() == entry["historical_source_sha256"], item + ": historical hash drift")
        historical = json.loads(contents)
        require(historical["id"] == item and historical["status"] == entry["historical_status"], item + ": historical status drift")
        require(set(entry["target_slices"]).issubset(SLICES) and entry["target_slices"], item + ": unknown target slice")
        require(entry["hybrid_state"] in ("pending", "in_progress", "verified", "blocked"), item + ": unknown hybrid_state")
        require(entry["hybrid_state"] != "verified" or entry["evidence"], item + ": unproved hybrid completion")
        counts[entry["historical_status"]] += 1
    require(dict(counts) == {"done": 25, "blocked": 1, "todo": 7}, "Historical FOUNDATION summary drift")

    catalog_path = MANIFESTS / "profiles.json"
    catalog = json.loads(catalog_path.read_text()) if catalog_path.exists() else json.loads((PLAN / "service-catalog.json").read_text())
    profiles = {p["id"]: p for p in catalog["profiles"]}
    require(len(profiles) == 15, "Expected 15 runtime profiles")
    expected_pairs = {(p["id"], role) for p in profiles.values() for role in p["process_roles"]}
    budget = document("resource-budgets")
    allocations = budget["process_allocations"]
    require(len(allocations) == len(expected_pairs) == 56, "Process allocation count drift")
    require({(a["runtime"], a["process"]) for a in allocations} == expected_pairs, "Missing/unknown process budget")
    actual_connections = 0
    for allocation in allocations:
        expected = allocation["replicas"] * allocation["max_concurrent_processes"] * allocation["connections_per_process"]
        require(expected == allocation["connection_cap"] and expected >= 0, "Invalid connection allocation")
        if allocation["runtime"] == "admin":
            require(expected == 0, "Admin must not receive a business DB connection budget")
        actual_connections += expected
    extras = budget["additional_allocations"]
    require(len({x["kind"] for x in extras}) == len(extras), "Duplicate additional connection allocation")
    actual_connections += sum(x["instances"] * x["connections_per_instance"] for x in extras)
    require(actual_connections == budget["total_budgeted_connections"], "Total connection budget mismatch")
    require(actual_connections + budget["unallocated_connections"] == budget["postgres_max_connections"], "PostgreSQL capacity accounting mismatch")
    require(budget["unallocated_connections"] >= 0, "Connection budget exceeds PostgreSQL cap")
    require(all(value > 0 for value in budget["deadlines_ms"].values()), "Missing bounded timeout")
    require(budget["dataset"]["status"] != "verified" or budget.get("dataset_evidence"), "Unproved load dataset")

    transitions = document("requirement-transitions")["requirements"]
    required = {"INV-83", "EVENT-RETRY", "IDENTITY-AUTH", "FILES-BINDING", "MODULE-TESTS", "RUNTIME-ARTIFACT", "RUNTIME-DDL"}
    require(len(transitions) == len(required) and {x["id"] for x in transitions} == required,
            "Requirement-transition coverage drift")
    for item in transitions:
        require(all(item.get(key) for key in ("old", "new", "preserved", "owner_module", "target_outcomes", "slices", "status")),
                item["id"] + ": incomplete requirement transition")
        require(set(item["slices"]).issubset(SLICES), item["id"] + ": unknown slice")
        for path in item["existing_tests"]:
            source_path(path)
        require(item["status"] != "verified" or item["evidence"], item["id"] + ": no implementation evidence")
    return {"status": "PASS_static_inputs_only", "obligations": len(crosswalk), "historical_statuses": dict(counts),
            "profiles": len(profiles), "process_pairs": len(expected_pairs), "budgeted_connections": actual_connections,
            "postgres_max_connections": budget["postgres_max_connections"], "requirement_transitions": len(transitions)}


if __name__ == "__main__":
    try:
        print(json.dumps(check(), ensure_ascii=False))
    except (ValueError, KeyError, OSError, json.JSONDecodeError) as error:
        print("Hybrid program input check failed: " + str(error), file=sys.stderr)
        raise SystemExit(1)
