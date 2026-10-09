#!/usr/bin/env python3
"""Finite no-build negatives and inert retention fixtures; exact owned cleanup."""
import ast
import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess
import tarfile

ROOT = Path('/home/vostrikov/projects/edufy')
assert Path.cwd() == ROOT
OUT = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail-correction'
SCRIPT = OUT / 'prepare-context.py'
spec = importlib.util.spec_from_file_location('prepare_context', SCRIPT)
p = importlib.util.module_from_spec(spec)
exec(compile(SCRIPT.read_text(), str(SCRIPT), 'exec'), p.__dict__)
SCRATCH, CONTEXT = p.SCRATCH, p.CONTEXT
assert not SCRATCH.exists() and not SCRATCH.is_symlink()
commands, checks = [], {}

def run(argv, expected=0, env=None, cwd=ROOT):
    result = subprocess.run(argv, cwd=cwd, env=env, capture_output=True, text=True)
    commands.append({'argv': list(map(str, argv)), 'cwd': str(cwd), 'exit': result.returncode,
                     'stdout': result.stdout, 'stderr': result.stderr})
    assert result.returncode == expected, (argv, result.returncode, result.stderr)
    return result

def reject_both():
    for mode in ['validate', 'prepare']:
        run(['python3', '-B', str(SCRIPT), mode], 2)

try:
    first = json.loads(run(['python3', '-B', str(SCRIPT), 'prepare']).stdout)
    repeat = json.loads(run(['python3', '-B', str(SCRIPT), 'prepare']).stdout)
    assert first == repeat and first['ini_count'] == 16
    assert len([x for x in first['inventory'] if x['type'] == 'regular_file']) == 24
    checks['fresh_and_repeat_identical'] = True
    (OUT / 'context-inventory.json').write_text(json.dumps(first, indent=2, sort_keys=True) + '\n')
    for name, relative, kind in [('extra_php','inputs/unlisted-owner.php','file'),
        ('seventeenth_ini','inputs/conf.d/zzz-seventeenth.ini','file'),
        ('symlink','inputs/alien-link','link'), ('fifo','inputs/alien-fifo','fifo'),
        ('extra_directory','inputs/extra-directory','dir')]:
        target = CONTEXT / relative
        if kind == 'file': target.write_text('inert dry contamination\n')
        elif kind == 'link': target.symlink_to('sha256sums')
        elif kind == 'fifo': os.mkfifo(target)
        else: target.mkdir()
        reject_both()
        assert target.exists() or target.is_symlink()
        target.rmdir() if kind == 'dir' else target.unlink()
        run(['python3','-B',str(SCRIPT),'validate'])
        checks[name + '_prepare_and_prebuild_rejected'] = True
    archive = CONTEXT / 'inputs/php-8.5.8.tar.xz'
    raw = archive.read_bytes()
    archive.write_bytes(raw[:-1] + bytes([raw[-1] ^ 1]))
    reject_both()
    archive.write_bytes(raw)
    checks['corrupt_archive_prepare_and_prebuild_rejected'] = True
    sums = CONTEXT / 'inputs/sha256sums'
    raw = sums.read_bytes()
    sums.unlink(); sums.mkdir()
    reject_both()
    sums.rmdir(); sums.write_bytes(raw)
    checks['required_file_wrong_type_rejected'] = True
    run(['python3','-B',str(SCRIPT),'validate'])
    corrupt = SCRATCH / 'corrupt-input.source'
    corrupt.write_bytes(b'corrupt input fixture\n')
    try:
        p.regular_bytes(corrupt, p.DOWNLOADS[0][2])
        raise AssertionError('corrupt source accepted')
    except ValueError as error:
        assert 'hash mismatch' in str(error)
    checks['source_archive_hash_guard_rejected'] = True
    shell = OUT / 'build-extensions.sh'
    run(['sh','-n',str(shell)])
    text = shell.read_text()
    for marker in ['retain_module "$module"', 'retain_module redis', 'sha256sum -c build-evidence.sha256']:
        assert text.index(marker) < text.index('docker-php-source delete')
    modules = ['bcmath','exif','gd','intl','pcntl','pdo_mysql','pdo_pgsql','pgsql','sockets','zip','redis']
    assert "BUNDLED='" + ' '.join(modules[:-1]) + "'" in text
    for archive_name, names, prefix in [('php-8.5.8-tar.source',modules[:-1],'php-8.5.8/ext/'),
        ('redis-6.3.0-tar.source',['redis'],'redis-6.3.0/')]:
        with tarfile.open(ROOT / 'storage/hybrid/native-startup-authority-detail' / archive_name) as tar:
            members = tar.getnames()
        for module in names:
            root = prefix + module + '/' if module != 'redis' else prefix
            assert any(x.startswith(root) and x.endswith('config.m4') for x in members)
    retained = []
    for module in modules:
        source = SCRATCH / 'fixtures' / module
        source.mkdir(parents=True)
        for file in ['config.log','config.status','Makefile']:
            (source/file).write_text('inert fixture '+module+' '+file+'\n')
        (source/'config.h').write_text('#define FIXTURE_FEATURE 1\n')
        (source/'nested').mkdir()
        (source/'nested/feature.h').write_text('#define NESTED_FIXTURE 1\n')
        output = SCRATCH/'fixture-outputs'/(module+'.so')
        output.parent.mkdir(exist_ok=True)
        output.write_bytes(('NOT ELF: inert fixture '+module).encode())
        record = SCRATCH/'retained/modules'/module
        archive_hash = p.DOWNLOADS[1 if module == 'redis' else 0][2]
        prefix = 'redis-6.3.0/' if module == 'redis' else 'php-8.5.8/ext/'+module+'/'
        code = '''helper=$1
fixture_evidence=$2
fixture_record=$3
fixture_source=$4
fixture_module=$5
fixture_output=$6
fixture_archive=$7
fixture_prefix=$8
set -- --definitions-only
. "$helper"
EVIDENCE=$fixture_evidence
RECORD=$fixture_record
record_source "$fixture_source" "$RECORD"
run_recorded configure printf '%s\\n' 'inert configure fixture'
run_recorded make printf '%s\\n' 'inert compiler fixture'
run_recorded install printf '%s\\n' 'inert install fixture'
retain_module "$fixture_module" "$fixture_source" "$fixture_output" "$fixture_archive" "$fixture_prefix"
'''
        run(['sh','-c',code,'retention-dry',str(shell),str(SCRATCH/'retained'),str(record),str(source),
            module,str(output),archive_hash,prefix], env={'PATH':'/usr/bin:/bin','LC_ALL':'C','FIXTURE_ONLY':'1'})
        for file in ['config.log','config.status','config.h','Makefile']:
            assert (record/'generated'/file).read_bytes() == (source/file).read_bytes()
        assert (record/'generated/headers/nested/feature.h').read_bytes() == (source/'nested/feature.h').read_bytes()
        assert (record/'output'/(module+'.so')).read_bytes() == output.read_bytes()
        assert (record/'source-archive.sha256').read_text().strip() == archive_hash
        assert (record/'module-name').read_text().strip() == module
        assert 'config.cache\tabsent' in (record/'absent-alternatives.tsv').read_text()
        shutil.rmtree(source)
        run(['sha256sum','-c','records.sha256'], cwd=record)
        retained.append({'module':module,'manifest_sha256':p.sha((record/'records.sha256').read_bytes()),
                         'source_deleted_after_retention':not source.exists(),'no_compilation':True})
    checks['all_11_modules_preserved_before_cleanup'] = retained
    for py in [SCRIPT,Path(__file__)]: ast.parse(py.read_text())
    recipe = (OUT/'Dockerfile.proposed').read_text()
    lines, i = recipe.splitlines(), 0
    while i < len(lines):
        if lines[i].startswith('RUN '):
            body = lines[i][4:]
            if body.startswith('--network=none '): body = body[len('--network=none '):]
            while body.endswith('\\'):
                body = body[:-1]+'\n'+lines[i+1]; i += 1
            run(['sh','-n','-c',body])
        i += 1
    checks['python_and_all_recipe_shell_syntax'] = True
    assert recipe.count('COPY inputs/conf.d/') == 16
    assert 'inputs/**' not in (CONTEXT/'.dockerignore').read_text()
    checks['exact_literal_whitelist_and_16_ini_copy'] = True
finally:
    if SCRATCH.exists():
        p.ancestors(SCRATCH)
        shutil.rmtree(SCRATCH)
    assert not SCRATCH.exists() and not SCRATCH.is_symlink()
    (OUT/'commands.json').write_text(json.dumps(commands,indent=2,sort_keys=True)+'\n')
    (OUT/'checks.json').write_text(json.dumps(checks,indent=2,sort_keys=True)+'\n')
print(json.dumps({'checks':len(checks),'commands':len(commands),'scratch_removed':True},sort_keys=True))
