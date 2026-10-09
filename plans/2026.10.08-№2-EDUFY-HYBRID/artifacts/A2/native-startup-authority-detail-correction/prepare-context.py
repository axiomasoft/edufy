#!/usr/bin/env python3
"""Finite owned context preparation/validation only; never invokes Docker."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import stat

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-startup-authority-detail-correction'
ORIGINAL = PLAN / 'artifacts/A2/native-startup-authority-detail'
SCRATCH = ROOT / 'storage/hybrid/native-authority-detail-correction-9e6d2a'
CONTEXT = SCRATCH / 'build-context'
DOWNLOADS = [
    ('php-8.5.8-tar.source', 'php-8.5.8.tar.xz', '58910198d19e873048fe87cdfe16bc790025417ede3d1651bfa1c4b533d573f2'),
    ('redis-6.3.0-tar.source', 'redis-6.3.0.tgz', '0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5'),
    ('composer-2.10.2.source', 'composer.phar', '5ee7125f8a30a34d246cefdc0bc85b8a783b28f2aec968994118512350d28027'),
    (None, 'InRelease', '98b25b5cd185c59d34aa6e4c3e9b5b8f01bbe9d104fe2dcfbcd30dc0a14a59ed'),
]


def sha(raw):
    return hashlib.sha256(raw).hexdigest()


def ancestors(path):
    """lstat every existing component, including the final one; never follow links."""
    if not path.is_absolute() or '..' in path.parts:
        raise ValueError('unsafe path')
    for item in [*reversed(path.parents), path]:
        try:
            mode = item.lstat().st_mode
        except FileNotFoundError:
            continue
        if not stat.S_ISDIR(mode):
            raise ValueError(f'not a real directory: {item}')


def regular_bytes(path, digest=None):
    ancestors(path.parent)
    # O_NOFOLLOW also closes the final-component link-following hazard.
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as handle:
        if not stat.S_ISREG(os.fstat(handle.fileno()).st_mode):
            raise ValueError(f'not a regular file: {path}')
        raw = handle.read()
    if digest is not None and sha(raw) != digest:
        raise ValueError(f'hash mismatch: {path.name}')
    return raw


def expected_files():
    if Path.cwd() != ROOT:
        raise ValueError('wrong cwd')
    files = {'Dockerfile': regular_bytes(OUT / 'Dockerfile.proposed')}
    files['inputs/build-extensions.sh'] = regular_bytes(OUT / 'build-extensions.sh')
    for original_name, name, digest in DOWNLOADS:
        source = (ROOT / 'storage/hybrid/native-startup-authority-detail' / original_name
                  if original_name else ORIGINAL / 'debian-inrelease.source')
        files['inputs/' + name] = regular_bytes(source, digest)
    files['inputs/sha256sums'] = ''.join(f'{d}  {n}\n' for _, n, d in DOWNLOADS).encode()
    native = PLAN / 'artifacts/A2/primary-launch-implementation/native-audit/native-bytes.json'
    data = json.loads(regular_bytes(native, '57518af22fcd65cda9d679fb7e5a95d319a17c8c35d5b4af99864292e1c10109'))
    original_receipt = json.loads(regular_bytes(ORIGINAL / 'context-preparation.json',
        'bf35c830645a31fa63fb22c30f268dfb0011cb174c7adf45017b527499226e32'))
    if len(original_receipt['ini_files']) != 16:
        raise ValueError('INI cardinality')
    for item in original_receipt['ini_files']:
        path = item['path']
        if Path(path).parent != Path('/usr/local/etc/php/conf.d'):
            raise ValueError('INI path')
        raw = data['configuration'][path].encode()
        if sha(raw) != item['sha256']:
            raise ValueError('INI hash')
        name = 'inputs/conf.d/' + Path(path).name
        if name in files:
            raise ValueError('duplicate INI')
        files[name] = raw
    # Each admitted file is named literally; no inputs/** exception.
    dirs = sorted({str(parent) for name in files for parent in Path(name).parents
                   if str(parent) != '.'})
    files['.dockerignore'] = ('**\n' + ''.join('!' + d + '/\n' for d in dirs)
                              + ''.join('!' + f + '\n' for f in sorted(files))
                              + '!.dockerignore\n').encode()
    return files


def inventory(files):
    dirs = {str(p) for n in files for p in Path(n).parents if str(p) != '.'}
    return sorted([{'path': d, 'type': 'directory', 'sha256': None} for d in dirs] +
                  [{'path': n, 'type': 'regular_file', 'sha256': sha(raw)}
                   for n, raw in files.items()], key=lambda r: r['path'])


def owned_context(path):
    if path.parent != SCRATCH or path.name != 'build-context':
        raise ValueError('not the exact leased context')
    ancestors(path.parent)


def validate(path=CONTEXT, files=None):
    owned_context(path)
    ancestors(path)
    files = expected_files() if files is None else files
    actual = []
    def visit(directory):
        for child in sorted(directory.iterdir()):
            mode = child.lstat().st_mode
            rel = str(child.relative_to(path))
            if stat.S_ISDIR(mode):
                actual.append({'path': rel, 'type': 'directory', 'sha256': None})
                visit(child)
            elif stat.S_ISREG(mode):
                actual.append({'path': rel, 'type': 'regular_file', 'sha256': sha(regular_bytes(child))})
            else:
                raise ValueError(f'forbidden file type: {rel}')
    visit(path)
    actual.sort(key=lambda r: r['path'])
    if actual != inventory(files):
        raise ValueError('complete inventory mismatch (extra/missing/type/bytes)')
    # source_free is derived only after the complete checked inventory equals
    # the finite recipe/toolchain/archive/16-INI whitelist. No owner PHP source.
    return {'schema_version': 1, 'context': str(path.relative_to(ROOT)),
            'inventory': actual, 'inventory_sha256': sha(json.dumps(actual, sort_keys=True).encode()),
            'recipe_sha256': sha(files['Dockerfile']), 'source_free': True,
            'source_free_scope': 'no application/owner source; verified upstream archives and build helper only',
            'ini_count': len([n for n in files if n.startswith('inputs/conf.d/')]),
            'product_build_performed': False}


def prepare():
    owned_context(CONTEXT)
    files = expected_files()  # Validate all read-only inputs before any write.
    if CONTEXT.exists() or CONTEXT.is_symlink():
        # Repeat is read-only and accepted only if the entire context is exact.
        return validate(files=files)
    SCRATCH.mkdir(mode=0o700, exist_ok=True)
    ancestors(SCRATCH)
    CONTEXT.mkdir(mode=0o700, exist_ok=False)
    for name, raw in sorted(files.items()):
        dest = CONTEXT / name
        dest.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        with dest.open('xb') as handle:
            handle.write(raw)
    return validate(files=files)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('operation', choices=['prepare', 'validate'])
    args = parser.parse_args()
    try:
        receipt = prepare() if args.operation == 'prepare' else validate()
    except (ValueError, OSError) as error:
        parser.exit(2, f'rejected: {error}\n')
    print(json.dumps(receipt, indent=2, sort_keys=True))
