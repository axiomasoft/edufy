"""Check inventory structure only; success does not certify product coverage."""
from pathlib import Path
import json
import re

root = Path(__file__).resolve().parents[3]
artifact = Path(__file__).with_name('P5.5-attempt2-source-inventory.json')
inventory = json.loads(artifact.read_text())
catalog = (root / 'docs/03_Dev/design/processes/SCENARIO_CATALOG.md').read_text()
ids = re.findall(r'^\| (SC-[A-Z0-9-]*[0-9])', catalog, re.M)
assert len(ids) == len(set(ids)) == 105
assert {row['invariant'] for row in inventory['invariants']} == set(range(1, 140))
assert len(inventory['fsm_acceptance']) == 86
assert len({(row['source'], row['ac']) for row in inventory['fsm_acceptance']}) == 86
for row in inventory['invariants'] + inventory['fsm_acceptance']:
    assert set(row['scenario_ids']) <= set(ids), row
    assert all((root / path).exists() for path in row['test_paths']), row
for number in (126, 133, 139):
    assert next(row for row in inventory['invariants'] if row['invariant'] == number)['status'] == 'not implemented'
print('Inventory valid: 105 SC-ID / 139 INV / 86 AC. Overall coverage remains RED.')
