#!/usr/bin/env python3
"""Compare two real canonical serial tuples with the same ordered batch tuples.

Usage:
  python3 audits/2026-10-30-validation-performance/cross-owner-check.py \
    --serial <marketplace-result.json> <billing-result.json> \
    --batch <tuple-1.json> <tuple-2.json>

This reads runner evidence and the run storage paths; it executes no tests or Docker.
The exact invocations must use cross-owner-batch.json selectors. A test-ID digest
proves identical selected cases between modes; it cannot reveal a method name.
"""
import argparse
import copy
import hashlib
import json
import os
from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parents[2]
PLAN = Path(__file__).with_name("cross-owner-batch.json")
EXPECTED = [
    ("Marketplace", "integration", "modules/commerce/Marketplace/tests/Feature/MarketplaceSchemaTest.php"),
    ("Billing", "application", "modules/commerce/Billing/tests/Feature/Schema/BillingSchemaTest.php"),
]
SHA256 = re.compile(r"[0-9a-f]{64}\Z")


def need(condition, reason):
    if not condition:
        raise ValueError(reason)


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(",", ":")).encode()).hexdigest()


def object_at(value, key, context):
    result = value.get(key)
    need(isinstance(result, dict), f"{context}.{key}: object required")
    return result


def validate(path, index, mode):
    result = json.loads(path.read_text())
    context = f"{mode}[{index + 1}]"
    need(isinstance(result, dict), f"{context}: runner result object required")
    module, suite, expected_file = EXPECTED[index]
    for key, expected in {
        "kind": "module", "service": "commerce", "target": module, "suite": suite,
        "status": "passed", "exit": 0, "runner_exit": 0,
        "tests": 1, "passed": 1, "failed": 0, "errors": 0, "skipped": 0,
    }.items():
        need(type(result.get(key)) is type(expected) and result[key] == expected,
             f"{context}.{key}: unexpected outcome or selected contour")
    need(type(result.get("assertions")) is int and result["assertions"] > 0,
         f"{context}.assertions: positive assertion count required")
    need(result.get("messages") == [], f"{context}.messages: unexpected diagnostics")
    files = object_at(result, "files", context)
    need(set(files) == {expected_file}, f"{context}.files: unexpected selected test file")
    need(files[expected_file] == {"passed": 1, "failed": 0, "errors": 0, "skipped": 0},
         f"{context}.files: file did not execute exactly one successful case")
    test_hash = result.get("test_ids_sha256")
    need(isinstance(test_hash, str) and SHA256.fullmatch(test_hash) is not None
         and test_hash != hashlib.sha256(b"[]").hexdigest(),
         f"{context}.test_ids_sha256: nonempty selection digest required")
    run = result.get("run_id")
    need(isinstance(run, str) and re.fullmatch(r"[a-z][a-z0-9_]{0,31}", run) is not None,
         f"{context}.run_id: invalid guarded run ID")
    trace = object_at(result, "trace", context)
    window = object_at(trace, "window", context + ".trace")
    need(set(window) == {"started", "finished"} and all(
        type(window[key]) in (int, float) and window[key] > 0 for key in window
    ) and window["finished"] >= window["started"], f"{context}.trace.window: invalid run interval")
    inputs = object_at(trace, "inputs", context + ".trace")
    need(isinstance(inputs.get("sha256"), str) and SHA256.fullmatch(inputs["sha256"]) is not None,
         f"{context}.trace.inputs: input digest required")
    need(isinstance(trace.get("revision"), str) and re.fullmatch(r"[0-9a-f]{40}", trace["revision"]) is not None,
         f"{context}.trace.revision: concrete revision required")
    storage = f"apps/commerce/storage/framework/testing/runs/{run}"
    need(trace.get("storage") == storage, f"{context}.trace.storage: unexpected run-owned storage path")
    need(not os.path.lexists(ROOT / storage), f"{context}: recorded run storage still exists after cleanup")
    for app in (ROOT / "apps").iterdir():
        need(not os.path.lexists(app / "storage/framework/testing/runs" / run),
             f"{context}: owner app run storage still exists after cleanup")
    database = object_at(trace, "database", context + ".trace")
    need("error" not in database, f"{context}.trace.database: database observation failed")
    database_name = f"edufy_{run}_test"
    endpoint = f"pgsql:5432/{database_name}"
    need(database.get("endpoint") == endpoint and database.get("schema") == "commerce",
         f"{context}.trace.database: endpoint/schema differs from the guarded run")
    schemas = database.get("schemas_with_tables")
    need(isinstance(schemas, list) and all(isinstance(value, str) for value in schemas)
         and schemas == sorted(set(schemas)), f"{context}.trace.database: invalid schema observation")
    if index == 0:
        need({"identity", "commerce"} <= set(schemas) <= {"identity", "commerce", "integration"},
             f"{context}: real Identity/Commerce table-bearing schemas required, with no unexpected owner")
    else:
        need(schemas == ["commerce"], f"{context}: owner-only tuple inherited foreign table-bearing schemas")
    migrations = object_at(database, "migrations", context + ".trace.database")
    need(type(migrations.get("count")) is int and migrations["count"] > 0
         and isinstance(migrations.get("names"), list) and len(migrations["names"]) == migrations["count"]
         and isinstance(migrations.get("sha256"), str) and SHA256.fullmatch(migrations["sha256"]) is not None,
         f"{context}: migration trace is missing or incomplete")
    application = object_at(trace, "application", context + ".trace")
    need(application.get("service") == "commerce", f"{context}: wrong application composed")
    need(application.get("composition") == ("whole application" if index == 0 else "narrowed"),
         f"{context}: wrong application composition")
    providers = application.get("providers")
    need(isinstance(providers, list) and "Billing\\BillingServiceProvider" in providers,
         f"{context}: Billing provider missing")
    need(("Marketplace\\MarketplaceServiceProvider" in providers) == (index == 0),
         f"{context}: Marketplace provider composition changed")
    application_database = object_at(application, "database", context + ".trace.application")
    need(application_database.get("database") == database_name
         and application_database.get("host") == "pgsql"
         and str(application_database.get("port")) == "5432"
         and application_database.get("search_path") == "commerce",
         f"{context}: application uses a different run database")
    # ServiceTestCase records the initial administrator before OwnerRuntimeFixture changes LOGIN.
    need(database.get("login") == "edufy_baseline" and application_database.get("username") == "edufy_baseline",
         f"{context}: initial administrator trace unexpectedly changed")
    normalized = copy.deepcopy(result)
    normalized["run_id"] = "<run>"
    normalized["trace"]["window"] = "<run interval>"
    normalized["trace"]["storage"] = "<run storage>"
    normalized["trace"]["database"]["endpoint"] = "<run endpoint>"
    normalized["trace"]["application"]["database"]["database"] = "<run database>"
    return result, normalized


def difference(left, right, path="$"):
    if type(left) is not type(right):
        return path
    if isinstance(left, dict):
        if set(left) != set(right):
            return path + ".<keys>"
        for key in left:
            found = difference(left[key], right[key], path + "." + key)
            if found:
                return found
    elif isinstance(left, list):
        if len(left) != len(right):
            return path + ".<length>"
        for index, (a, b) in enumerate(zip(left, right)):
            found = difference(a, b, f"{path}[{index}]")
            if found:
                return found
    elif left != right:
        return path
    return None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--serial", type=Path, nargs=2, required=True, metavar=("MARKETPLACE", "BILLING"))
    parser.add_argument("--batch", type=Path, nargs=2, required=True, metavar=("MARKETPLACE", "BILLING"))
    args = parser.parse_args()
    modes = {}
    for mode in ("serial", "batch"):
        rows = [validate(path, index, mode) for index, path in enumerate(getattr(args, mode))]
        need(rows[1][0]["trace"]["window"]["started"] >= rows[0][0]["trace"]["window"]["finished"],
             f"{mode}: owner-only tuple did not follow the boundary tuple")
        modes[mode] = rows
    all_results = [row[0] for rows in modes.values() for row in rows]
    for field in ("run_id",):
        need(len({row[field] for row in all_results}) == 4, f"{field}: runs are not distinct")
    for field in ("endpoint",):
        need(len({row["trace"]["database"][field] for row in all_results}) == 4,
             f"{field}: databases are not distinct")
    need(len({row["trace"]["storage"] for row in all_results}) == 4, "run storage paths are not distinct")
    batch_ids = [row[0]["run_id"] for row in modes["batch"]]
    need(batch_ids[0].endswith("_1") and batch_ids[1] == batch_ids[0][:-2] + "_2",
         "batch tuples do not have ordered IDs belonging to one batch")
    comparisons = []
    for index, expected in enumerate(EXPECTED):
        serial, normalized_serial = modes["serial"][index]
        batch, normalized_batch = modes["batch"][index]
        mismatch = difference(normalized_serial, normalized_batch)
        need(mismatch is None, f"tuple {index + 1}: normalized serial/batch mismatch at {mismatch}")
        comparisons.append({
            "target": expected[0], "suite": expected[1], "file": expected[2],
            "tests": serial["tests"], "assertions": serial["assertions"],
            "test_ids_sha256": serial["test_ids_sha256"],
            "serial_schemas_with_tables": serial["trace"]["database"]["schemas_with_tables"],
            "batch_schemas_with_tables": batch["trace"]["database"]["schemas_with_tables"],
            "normalized_result_sha256": digest(normalized_serial),
            "serial": str(args.serial[index]), "batch": str(args.batch[index]),
            "serial_run_id": serial["run_id"], "batch_run_id": batch["run_id"],
            "storage_removed": True,
        })
    print(json.dumps({
        "status": "passed",
        "plan": str(PLAN.relative_to(ROOT)),
        "comparisons": comparisons,
        "normalization": [
            "run_id", "trace.window", "trace.storage", "trace.database.endpoint",
            "trace.application.database.database",
        ],
        "role_evidence": (
            "The selected real Marketplace K1 case asserts commerce_runtime LOGIN, "
            "Identity ORM absence and SQLSTATE 23503 for an absent canonical Identity account. "
            "The application/database trace records the initial edufy_baseline administrator."
        ),
        "limits": [
            "Exact selectors come from the recorded canonical commands and checked-in plan; "
            "equal test-ID digests cannot independently decode a method name.",
            "Schema observations cover table-bearing schemas, not empty namespaces, views or all grants/RLS.",
            "Run database names and storage are checked here; Compose/cluster cleanup and command exits "
            "are evidenced separately by the wrapper outcomes and timing logs.",
            "Owner package source snapshots are not fully included by the existing consumer input digest.",
        ],
    }, indent=2))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, TypeError) as error:
        print(json.dumps({"status": "failed", "reason": str(error)}, indent=2))
        sys.exit(1)

