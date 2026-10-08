from pathlib import Path
import hashlib
import json
import shutil
import sys

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
from artifacts import invoke_projection

STAGE = ROOT / 'storage/hybrid/small-profiles/probe-tree'
STAGE.parent.mkdir(parents=True, exist_ok=True)
if STAGE.exists():
    shutil.rmtree(STAGE)
STAGE.mkdir()


def put(source: Path) -> None:
    destination = STAGE / source.relative_to(ROOT)
    destination.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(source, destination)


def tree(source: Path) -> None:
    for path in source.rglob('*'):
        if path.is_file() and not path.is_symlink() and not {'tests', '.git', '__pycache__'} & set(path.relative_to(source).parts):
            put(path)


for module in ['Tutoring', 'Showcase']:
    tree(ROOT / 'Modules' / module)
tree(ROOT / 'app/Runtime')
tree(ROOT / 'bootstrap')
for entry in json.loads((ROOT / 'architecture/manifests/kernel.json').read_text())['files']:
    put(ROOT / (entry.get('destination') or entry['source']['path']))
contracts = json.loads((ROOT / 'architecture/manifests/contracts.json').read_text())['contracts']
for entry in contracts:
    if {'learning', 'public'} & set(entry['consumers']):
        put(ROOT / entry['source']['path'])

classmap = sorted(path.relative_to(STAGE).as_posix() for path in STAGE.rglob('*.php'))
request = {
    'runtime': 'public',
    'revision': 'small-profiles-local-reviewed-worktree',
    'lock': 'composer.lock',
    'composer_json': 'composer.json',
    'roots': ['laravel/framework'],
    'satisfiers': {},
    'autoload': {'classmap': classmap},
    'suffix': 'A2SmallProfiles',
}
(STAGE / 'request.json').write_text(json.dumps(request, indent=2) + '\n')
plan = invoke_projection('plan', STAGE / 'request.json', STAGE, None, 'target')
(OUT / 'composer-plan.json').write_text(json.dumps(plan, indent=2) + '\n')
for package in plan['packages']:
    tree(ROOT / 'vendor' / package['name'])
final = invoke_projection('finalize', STAGE / 'projection.json', STAGE, None, 'target')
(OUT / 'composer-finalize.json').write_text(json.dumps(final, indent=2) + '\n')
inspection = invoke_projection('inspect', STAGE / 'projection.json', STAGE, None, 'target')
(OUT / 'composer-inspect.json').write_text(json.dumps(inspection, indent=2) + '\n')
(STAGE / 'storage/framework/views').mkdir(parents=True)

receipt = {
    'status': 'generated_small_profile_probe_tree_source_gate_pending',
    'stage_path': STAGE.relative_to(ROOT).as_posix(),
    'revision_is_commit_pin': False,
    'composer_projection': 'fresh target plan/finalize/inspect from current root lock; exact laravel/framework root',
    'packages': [item['name'] for item in plan['packages']],
    'owner_modules': ['Tutoring', 'Showcase'],
    'foreign_owner_modules_absent': True,
    'files': {
        path.relative_to(STAGE).as_posix(): hashlib.sha256(path.read_bytes()).hexdigest()
        for path in sorted(STAGE.rglob('*')) if path.is_file()
    },
}
(OUT / 'probe-tree-receipt.json').write_text(json.dumps(receipt, ensure_ascii=False, indent=2) + '\n')
print(json.dumps({'status': receipt['status'], 'files': len(receipt['files']), 'packages': len(plan['packages'])}))
