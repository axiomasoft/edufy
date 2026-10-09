#!/usr/bin/env python3
"""Read-only, exact-image provenance and immutable package requirements.

No container is created, no PHP executes, no database or global Docker query.
All subprocess outputs belong to this evidence directory.
"""
import hashlib
import json
from pathlib import Path
import subprocess

ROOT = Path('/home/vostrikov/projects/edufy')
OUT = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail'
IMAGE = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
assert Path.cwd() == ROOT
commands = []

def run(name, argv, timeout=45):
    try:
        result = subprocess.run(argv, cwd=ROOT, capture_output=True, timeout=timeout)
        code, stdout, stderr = result.returncode, result.stdout, result.stderr
    except subprocess.TimeoutExpired as exc:
        code, stdout, stderr = 124, exc.stdout or b'', exc.stderr or b''
    (OUT / (name + '.stdout')).write_bytes(stdout)
    (OUT / (name + '.stderr')).write_bytes(stderr)
    commands.append(dict(name=name, argv=argv, exit=code,
                         stdout_sha256=hashlib.sha256(stdout).hexdigest(),
                         stderr_sha256=hashlib.sha256(stderr).hexdigest()))
    return code, stdout

run('git-root', ['git', 'rev-parse', '--show-toplevel'])
code, raw = run('image-inspect', ['docker', 'image', 'inspect', IMAGE])
assert code == 0
image = json.loads(raw)[0]
run('image-history', ['docker', 'image', 'history', '--no-trunc', '--format', '{{json .}}', IMAGE])
run('buildx-version', ['docker', 'buildx', 'version'])

tree = ROOT / 'storage/hybrid/primary-launch-implementation-review/learning-cold'
artifact = json.loads((tree / 'artifact.json').read_bytes())
lock = json.loads((tree / 'composer.lock').read_bytes())
composer = json.loads((tree / 'composer.json').read_bytes())
required = {}
for package in [dict(name='projected-root', require=composer.get('require', {}))] + lock.get('packages', []):
    for name, constraint in package.get('require', {}).items():
        if name.startswith('ext-'):
            required.setdefault(name, []).append(dict(package=package['name'], constraint=constraint))
replacements = {p['name']: {k:v for k,v in p.get('provide', {}).items() if k.startswith('ext-')}
                for p in lock.get('packages', []) if any(k.startswith('ext-') for k in p.get('provide', {}))}
summary = dict(image_id=image['Id'], repo_digests=image.get('RepoDigests', []),
               repo_tags=image.get('RepoTags', []), platform={k:image.get(k) for k in ['Os','Architecture','Variant']},
               labels=image.get('Config', {}).get('Labels'),
               historical_tree=str(tree.relative_to(ROOT)),
               artifact_schema=artifact['schema_version'],
               artifact_sha256=hashlib.sha256((tree/'artifact.json').read_bytes()).hexdigest(),
               composer_sha256=hashlib.sha256((tree/'composer.json').read_bytes()).hexdigest(),
               lock_sha256=hashlib.sha256((tree/'composer.lock').read_bytes()).hexdigest(),
               package_count=len(lock.get('packages', [])), required_extensions=required,
               providers=replacements,
               safety=dict(containers_created=0, containers_started=0, database_access=False,
                           owner_mounts=0, networked_product_probes=0, ports=0,
                           native_primary_rerun=False, reason='unchanged reviewed evidence reused'))
(OUT / 'local-provenance-summary.json').write_text(json.dumps(summary, indent=2, sort_keys=True)+'\n')
(OUT / 'commands.json').write_text(json.dumps(commands, indent=2, sort_keys=True)+'\n')
print(json.dumps(summary, indent=2, sort_keys=True))
