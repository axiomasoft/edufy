#!/usr/bin/env python3
"""Independent detail-only checks. All mutation is in exact peer-owned scratch."""
import ast
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tarfile

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
AUTHOR = PLAN / 'artifacts/A2/native-startup-authority-detail-correction'
OUT = PLAN / 'artifacts/A2/native-startup-authority-detail-correction-recheck'
SCRATCH = ROOT / 'storage/hybrid/native-detail-peer-47d821'
COMMANDS = []
CHECKS = []

def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def save(name, data):
    (OUT / name).write_text(json.dumps(data, indent=2, sort_keys=True) + '\n')

def command(argv, expected=0, cwd=ROOT):
    p = subprocess.run(argv, cwd=cwd, text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    COMMANDS.append({'argv': argv, 'cwd': str(cwd), 'exit': p.returncode,
                     'stdout': p.stdout, 'stderr': p.stderr, 'expected_exit': expected})
    assert p.returncode == expected, (argv, p.returncode, p.stderr)
    return p

def record(name, **data):
    CHECKS.append({'check': name, 'status': 'PASS', **data})

def context_command(operation, expected=0):
    return command(['python3', '-B', str(SCRATCH / 'context-runner.py'), operation], expected)

def rejected_both(name):
    context_command('prepare', 2)
    context_command('validate', 2)
    record(name, prepare_exit=2, immediate_prebuild_validate_exit=2)

assert Path.cwd() == ROOT
assert command(['git', 'rev-parse', '--show-toplevel']).stdout.strip() == str(ROOT)
assert not SCRATCH.exists() and not SCRATCH.is_symlink()
assert command(['git', 'check-ignore', str(SCRATCH)]).returncode == 0
OUT.mkdir(parents=True, exist_ok=True)

# Exact immutable original and correction inputs: no live source lane is sampled.
readonly = json.loads((AUTHOR / 'read-only-before.json').read_text())
for path, expected in readonly.items():
    assert digest(ROOT / path) == expected, path
terminal = json.loads((AUTHOR / 'terminal-result.json').read_text())
for path, expected in terminal['evidence'].items():
    assert digest(ROOT / path) == expected, path
assert digest(AUTHOR / 'terminal-result.json') == '44b81492de14b8c7497990cd95430b4be4f6312aa6645e7ff205d8f66c4f4cbb'
readonly.update({path: value for path, value in terminal['evidence'].items()})
readonly[str((AUTHOR / 'terminal-result.json').relative_to(ROOT))] = digest(AUTHOR / 'terminal-result.json')
save('read-only-before.json', readonly)
record('exact pins and preserved immutable evidence', original_count=63, correction_evidence_count=12)

try:
    SCRATCH.mkdir(mode=0o700)
    # Execute the exact preparer module, relocating only its owned destination.
    runner = '''import importlib.util, json, pathlib, sys
spec = importlib.util.spec_from_file_location('peer_checked_preparer', %r)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
module.SCRATCH = pathlib.Path(%r)
module.CONTEXT = module.SCRATCH / 'build-context'
module.validate.__defaults__ = (module.CONTEXT, None)
try:
    data = module.prepare() if sys.argv[1] == 'prepare' else module.validate()
except (ValueError, OSError) as error:
    print('rejected: ' + str(error), file=sys.stderr)
    sys.exit(2)
print(json.dumps(data, sort_keys=True))
''' % (str(AUTHOR / 'prepare-context.py'), str(SCRATCH))
    (SCRATCH / 'context-runner.py').write_text(runner)
    fresh = json.loads(context_command('prepare').stdout)
    repeat = json.loads(context_command('prepare').stdout)
    immediate = json.loads(context_command('validate').stdout)
    assert fresh == repeat == immediate
    reference = json.loads((AUTHOR / 'context-inventory.json').read_text())
    assert fresh['inventory'] == reference['inventory']
    assert fresh['inventory_sha256'] == reference['inventory_sha256']
    assert fresh['source_free'] is True
    assert len(fresh['inventory']) == 26
    assert sum(x['type'] == 'regular_file' for x in fresh['inventory']) == 24
    assert fresh['ini_count'] == 16
    assert all(Path(x['path']).is_absolute() is False and '..' not in Path(x['path']).parts for x in fresh['inventory'])
    context = SCRATCH / 'build-context'
    exclusions = (context / '.dockerignore').read_text().splitlines()
    files = [x['path'] for x in fresh['inventory'] if x['type'] == 'regular_file']
    dirs = [x['path'] for x in fresh['inventory'] if x['type'] == 'directory']
    assert exclusions[0] == '**'
    assert set(exclusions[1:]) == {'!' + p for p in files} | {'!' + p + '/' for p in dirs}
    assert len(exclusions[1:]) == len(set(exclusions[1:]))
    assert not any('*' in x for x in exclusions[1:])
    assert 'context-inventory.json' not in files
    assert reference['inventory_sha256'] == hashlib.sha256(json.dumps(reference['inventory'], sort_keys=True).encode()).hexdigest()
    save('fresh-context.json', fresh)
    record('fresh repeat literal exception inventory and noncyclic receipt (Docker semantics checked separately)', file_count=24, directory_count=2,
           manifest='outside context; hashes inventory only, not itself', inventory_sha256=fresh['inventory_sha256'])
    for name, rel, raw in [('extra owner PHP', 'inputs/owner.php', b'<?php /* inert */\n'),
                           ('extra seventeenth INI', 'inputs/conf.d/extra.ini', b'; inert\n'),
                           ('extra manifest receipt', 'context-inventory.json', b'{}\n')]:
        target = context / rel
        target.write_bytes(raw)
        rejected_both(name)
        assert target.read_bytes() == raw
        target.unlink()
    extra_dir = context / 'inputs/extra-directory'
    extra_dir.mkdir()
    rejected_both('extra directory')
    assert extra_dir.is_dir()
    extra_dir.rmdir()
    for kind in ['symlink', 'FIFO']:
        target = context / 'inputs/forbidden-type'
        if kind == 'symlink':
            target.symlink_to(context / 'inputs/InRelease')
        else:
            os.mkfifo(target)
        rejected_both(kind)
        assert target.lstat()
        target.unlink()
    for rel in ['inputs/php-8.5.8.tar.xz', 'inputs/conf.d/docker-php-ext-gd.ini', 'Dockerfile', 'inputs/build-extensions.sh', 'inputs/sha256sums']:
        target = context / rel
        raw = target.read_bytes()
        target.write_bytes(raw + b'\n')
        rejected_both('byte drift: ' + rel)
        assert target.read_bytes() == raw + b'\n'
        target.write_bytes(raw)
    target = context / 'inputs/sha256sums'
    raw = target.read_bytes()
    target.unlink()
    target.mkdir()
    rejected_both('required regular file replaced by directory')
    target.rmdir()
    target.write_bytes(raw)
    # The exact context root and its parent may not be symlinks.
    moved = SCRATCH / 'parked-context'
    context.rename(moved)
    context.symlink_to(moved, target_is_directory=True)
    rejected_both('context root symlink')
    context.unlink()
    moved.rename(context)
    assert json.loads(context_command('validate').stdout)['inventory'] == fresh['inventory']
    # Test source guard on OWN inert file, not the original downloads.
    spec = importlib.util.spec_from_file_location('review_preparer', AUTHOR / 'prepare-context.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    bad = SCRATCH / 'bad-source'
    bad.write_bytes(b'inert corrupt archive\n')
    try:
        module.regular_bytes(bad, module.DOWNLOADS[0][2])
    except ValueError as error:
        assert 'hash mismatch' in str(error)
    else:
        raise AssertionError('input guard admitted corruption')
    record('source regular bytes hash guard rejects owned corrupt fixture')
    try:
        module.owned_context(SCRATCH / 'outside-leased-context')
    except ValueError:
        pass
    else:
        raise AssertionError('nonleased reconstruction path admitted')
    record('exact reconstruction boundary and no silent cleanup', rejected_lease_path=True)

    helper = AUTHOR / 'build-extensions.sh'
    shell = helper.read_text()
    command(['sh', '-n', str(helper)])
    command(['sh', str(helper), '--definitions-only'])
    for path in [AUTHOR / 'prepare-context.py', Path(__file__)]:
        ast.parse(path.read_text())
    recipe = (AUTHOR / 'Dockerfile.proposed').read_text()
    lines = recipe.splitlines()
    runs = []
    index = 0
    while index < len(lines):
        if lines[index].startswith('RUN '):
            value = lines[index][4:]
            while value.endswith('\\'):
                index += 1
                value = value[:-1] + lines[index]
            if value.startswith('--network=none '):
                value = value[len('--network=none '):]
            runs.append(value)
        index += 1
    for run in runs:
        command(['sh', '-n', '-c', run])
    assert 'FROM acquisition AS native-build' in recipe
    assert recipe.count('RUN --network=none') == 1
    assert 'docker-php-ext-install' not in recipe
    assert shell.index('retain_module "$module"') < shell.index('docker-php-source delete')
    assert shell.index('retain_module redis') < shell.index('docker-php-source delete')
    assert shell.index('sha256sum -c build-evidence.sha256') < shell.index('docker-php-source delete')
    assert shell.index('docker-php-source delete') < shell.index('rm -rf /usr/src/redis /inputs')
    assert 'find . -type f ! -path ./build-evidence.sha256' in shell
    record('Python parse shell syntax and source retention-before-cleanup order', recipe_run_count=len(runs))

    modules = 'bcmath exif gd intl pcntl pdo_mysql pdo_pgsql pgsql sockets zip redis'.split()
    php_archive = ROOT / 'storage/hybrid/native-startup-authority-detail/php-8.5.8-tar.source'
    redis_archive = ROOT / 'storage/hybrid/native-startup-authority-detail/redis-6.3.0-tar.source'
    with tarfile.open(php_archive) as tar:
        for name in modules[:-1]:
            assert tar.getmember('php-8.5.8/ext/' + name + '/config.m4').isfile()
    with tarfile.open(redis_archive) as tar:
        assert tar.getmember('redis-6.3.0/config.m4').isfile()
    # Only actual definitions are sourced; build_all is never invoked.
    fixture_driver = '''set -eu
fixture_helper=$1
fixture_evidence=$2
fixture_source=$3
fixture_module=$4
fixture_output=$5
fixture_archive=$6
fixture_prefix=$7
set -- --definitions-only
. "$fixture_helper"
EVIDENCE=$fixture_evidence
RECORD=$EVIDENCE/modules/$fixture_module
record_source "$fixture_source" "$RECORD"
cd "$fixture_source"
for label in phpize configure make install enable; do
    run_recorded "$label" printf '%s\\n' "INERT $label $fixture_module"
done
retain_module "$fixture_module" "$fixture_source" "$fixture_output" "$fixture_archive" "$fixture_prefix"
'''
    for number, name in enumerate(modules):
        source = SCRATCH / 'fixtures' / name
        source.mkdir(parents=True)
        (source / 'nested').mkdir()
        required = {p: ('INERT ' + name + ' ' + p + '\n').encode() for p in ['config.log', 'config.status', 'Makefile']}
        required['config.h'] = ('#define PEER_MODULE_' + name.upper() + ' 1\n').encode()
        required['nested/feature.h'] = b'#undef INERT_FEATURE_ABSENT\n#define INERT_FEATURE_PRESENT 1\n'
        # Alternate optional evidence present/absent; both paths must be explicit.
        optional = ['config.nice'] if number % 2 == 0 else ['config.cache']
        for p in optional:
            required[p] = ('INERT optional ' + p + '\n').encode()
        for p, raw in required.items():
            (source / p).write_bytes(raw)
        output = SCRATCH / 'outputs' / (name + '.so')
        output.parent.mkdir(exist_ok=True)
        output.write_bytes(('INERT NON-ELF ' + name + '\n').encode())
        archive = module.DOWNLOADS[1 if name == 'redis' else 0][2]
        prefix = 'redis-6.3.0/' if name == 'redis' else 'php-8.5.8/ext/' + name + '/'
        command(['sh', '-c', fixture_driver, 'peer-retention', str(helper), str(SCRATCH / 'retained'),
                 str(source), name, str(output), archive, prefix])
        retained = SCRATCH / 'retained/modules' / name
        # Snapshot evidence hash and then delete only this owned inert source.
        before = {str(p.relative_to(retained)): digest(p) for p in retained.rglob('*') if p.is_file()}
        shutil.rmtree(source)
        assert not source.exists()
        for p, raw in required.items():
            destination = retained / 'generated' / ('headers/' + p if p.endswith('.h') and p != 'config.h' else p)
            assert destination.read_bytes() == raw, (name, p)
        assert (retained / 'generated/headers/config.h').read_bytes() == required['config.h']
        absent = (retained / 'absent-alternatives.tsv').read_text().splitlines()
        assert len(absent) == 1
        missing = 'config.cache' if 'config.nice' in optional else 'config.nice'
        assert absent[0] == missing + '\tabsent in this phpize configure flow'
        for label in ['phpize', 'configure', 'make', 'install', 'enable']:
            assert (retained / (label + '.argv')).read_text().splitlines() == ['printf', '%s\\n', 'INERT ' + label + ' ' + name]
            assert (retained / (label + '.exit')).read_text() == '0\n'
            assert (retained / (label + '.cwd')).read_text().strip() == str(source)
            assert (retained / (label + '.environment')).stat().st_size > 0
            assert (retained / (label + '.stdout-stderr')).read_text() == 'INERT ' + label + ' ' + name + '\n'
        assert (retained / 'module-name').read_text().strip() == name
        assert (retained / 'source-archive.sha256').read_text().strip() == archive
        assert (retained / 'source-archive-prefix').read_text().strip() == prefix
        assert (retained / 'toolchain-base-digest').read_text().strip() == 'sha256:7004a596b6f59aca4b385ef8b3727964a7275f2482725f292ef47a57ed0c6c82'
        assert (retained / 'installed-output-path').read_text().strip() == str(output)
        assert (retained / 'output' / (name + '.so')).read_bytes() == output.read_bytes()
        assert (retained / 'installed-output.sha256').read_text().split()[0] == digest(output)
        assert 'INERT_FEATURE_PRESENT' in (retained / 'features.txt').read_text()
        assert (retained / 'source-symlinks.tsv').read_text() == ''
        assert (retained / 'source-special-files').read_text() == ''
        source_manifest = (retained / 'source-files.sha256').read_text().splitlines()
        assert len(source_manifest) == len(required)
        for row in source_manifest:
            expected, rel = row.split('  ', 1)
            assert hashlib.sha256(required[rel.removeprefix('./')]).hexdigest() == expected
        assert before == {str(p.relative_to(retained)): digest(p) for p in retained.rglob('*') if p.is_file()}
        command(['sha256sum', '-c', 'records.sha256'], cwd=retained)
        record('retention survives source cleanup: ' + name, evidence_count=len(before),
               optional_present=optional, optional_explicit_absent=missing, no_compilation=True)
    record('all eleven archive config paths and actual retention functions', modules=modules, output_kind='inert non-ELF')

    # Finite preservation of original features and published trust limitations.
    assert [line.split()[1] for line in recipe.splitlines() if line.startswith('COPY inputs/conf.d/')] == sorted([p for p in files if p.startswith('inputs/conf.d/')])
    for option in ['--with-freetype', '--with-jpeg', '--with-webp', '--with-avif', '--with-xpm',
                   '--enable-redis-session', '--enable-redis-json', '--disable-redis-igbinary',
                   '--disable-redis-msgpack', '--enable-redis-lzf', '--with-liblzf=/usr',
                   '--enable-redis-zstd', '--with-libzstd=/usr', '--enable-redis-lz4', '--with-liblz4=/usr']:
        assert option in shell
    report = (PLAN / 'execution/A2-native-startup-authority-detail-correction.md').read_text()
    for premise in ['12 shared', '16 INIs', '73-package', '124', '404', 'nonreproducible',
                    'still unresolved', 'HELD', 'no source', 'Cache reuse/network-mode compatibility is', 'unproven']:
        assert premise in report, premise
    future = json.loads((AUTHOR / 'future-command-contract.json').read_text())
    assert future['executed'] is False
    builds = [argv for argv in future['commands'] if argv[:3] == ['docker', 'buildx', 'build']]
    assert len(builds) == 2
    assert all(argv[argv.index('--builder') + 1] == future['builder'] for argv in builds)
    assert '--network=default' in builds[0] and '--network=none' in builds[1]
    assert '--cache-to' in builds[0] and '--cache-from' in builds[1]
    record('preserved feature pins and trust limits; future commands remain unexecuted', build_dependency='actual Debian lock and validated offline acquisition reuse')
finally:
    # Sole exact owned scratch; production and author scratch remain untouched.
    if SCRATCH.is_dir() and not SCRATCH.is_symlink():
        shutil.rmtree(SCRATCH)
    save('commands.json', COMMANDS)
    save('checks.json', CHECKS)
    after = {path: digest(ROOT / path) for path in readonly}
    save('read-only-after.json', after)
    assert after == readonly
    assert not SCRATCH.exists() and not SCRATCH.is_symlink()

print(json.dumps({'status': 'PASS_FINITE_INVENTORY_AND_RETENTION_CHECKS_WHITELIST_SEPARATE', 'checks': len(CHECKS), 'commands': len(COMMANDS),
                  'readonly_unchanged': len(readonly), 'own_scratch_removed': True}, sort_keys=True))
