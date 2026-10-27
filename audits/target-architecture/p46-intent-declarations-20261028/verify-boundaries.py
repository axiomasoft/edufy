"""Bounded preparation audit against the coordinator's starting HEAD; no network."""

import json
from pathlib import Path
import subprocess


def previous(path):
    return subprocess.check_output(["git", "show", f"HEAD:{path}"])


def read_json(path):
    return json.loads(Path(path).read_bytes())


operations_path = "contracts/platform/http/v1/operations.json"
before = json.loads(previous(operations_path))
after = read_json(operations_path)
intent_ids = ["platform.policy_intents.acquire", "platform.policy_intents.read"]
for operation in after["operations"]:
    if operation["id"] in intent_ids:
        assert len(operation["ports"]) == 2
        operation["ports"] = []
assert after == before, "Owner wire semantics changed beyond consumer declarations"
print("PASS: operation IDs, routes, kinds, examples and all other wire metadata unchanged")

for service in ["files", "notifications"]:
    path = f"apps/{service}/service.json"
    old = json.loads(previous(path))
    new = read_json(path)
    new["consumes"]["http"] = [op for op in new["consumes"]["http"] if op not in intent_ids]
    assert new == old, f"Unexpected service manifest change: {service}"
print("PASS: service manifests only add the two exact prepared consumes")

protected = [
    "apps/platform/service.json",
    "architecture/manifests/capabilities.json",
    "modules/platform/Platform/config/wire.php",
    "modules/files/Files/config/wire.php",
    "modules/notifications/Notifications/config/wire.php",
    "modules/files/Files/src/FilesServiceProvider.php",
    "modules/notifications/Notifications/src/NotificationsServiceProvider.php",
    "apps/platform/bootstrap/catalog/capabilities.json",
    "apps/files/bootstrap/catalog/capabilities.json",
    "apps/notifications/bootstrap/catalog/capabilities.json",
]
protected += [str(path) for path in Path("contracts/platform/http/v1").glob("policy-intents.*.schema.json")]
assert len(protected) == 14
for path in protected:
    assert Path(path).read_bytes() == previous(path), f"Activation or schema change: {path}"
print("PASS: owner provides, four schemas, providers, credentials, grants and capability catalogs unchanged")

graph = read_json("architecture/generated/dependencies.json")
for service, module in [("files", "Files"), ("notifications", "Notifications")]:
    expected = [
        {"method": method, "operation": f"platform.policy_intents.{method}",
         "owner": "platform", "port": f"{module}\\Application\\Ports\\Platform\\PolicyIntents"}
        for method in ["acquire", "read"]
    ]
    card = read_json(f"architecture/generated/modules/{module}.json")
    assert [row for row in card["consumes_http"] if row["operation"] in intent_ids] == expected
    assert [row for row in graph["modules"][module]["remote"] if row["operation"] in intent_ids] == expected
    diff = subprocess.check_output([
        "git", "diff", "--unified=0", "--",
        f"modules/{service}/{module}/src/Infrastructure/Clients/Platform/HttpPolicyIntents.php",
        f"modules/{service}/{module}/tests/Unit/Clients/Platform/HttpPolicyIntentsTest.php",
    ], text=True)
    assert not any(line.startswith("+use ") for line in diff.splitlines()), "Unexpected introduced import"
print("PASS: generated module/graph consumes agree; no introduced module imports")
