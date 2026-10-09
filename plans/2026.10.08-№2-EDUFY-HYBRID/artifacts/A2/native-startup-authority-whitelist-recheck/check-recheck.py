#!/usr/bin/env python3
"""Bounded independent whitelist review; no Docker/native/product execution."""
import ast
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-startup-authority-whitelist-recheck'
AUTHOR = PLAN / 'artifacts/A2/native-startup-authority-whitelist-correction'
OLD = PLAN / 'artifacts/A2/native-startup-authority-detail-correction'
PEER = PLAN / 'artifacts/A2/native-startup-authority-detail-correction-recheck'
SCRATCH = ROOT / 'storage/hybrid/native-whitelist-peer-903cad'
CONTEXT = SCRATCH / 'build-context'
COMMANDS = []

def sha(raw):
    return hashlib.sha256(raw).hexdigest()

def write(name, value):
    (OUT / name).write_text(json.dumps(value, indent=2, sort_keys=True) + '\n')

def call(argv, cwd=ROOT, env=None, expected=0):
    result = subprocess.run(argv, cwd=cwd, env=env, text=True, capture_output=True)
    COMMANDS.append({'argv': [str(x) for x in argv], 'cwd': str(cwd),
                     'environment': env, 'exit': result.returncode,
                     'stdout': result.stdout, 'stderr': result.stderr})
    write('commands.json', COMMANDS)
    assert result.returncode == expected, (argv, result.returncode, result.stderr)
    return result.stdout

def load_preparer():
    spec = importlib.util.spec_from_file_location('reviewed_preparer', AUTHOR / 'prepare-context.py')
    m = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(m)
    # Relocate only owned execution destinations, including Python's captured default.
    m.SCRATCH = SCRATCH
    m.CONTEXT = CONTEXT
    m.validate.__defaults__ = (CONTEXT, None)
    return m

if len(sys.argv) == 2:
    m = load_preparer()
    try:
        result = m.prepare() if sys.argv[1] == 'prepare' else m.validate()
    except (ValueError, OSError) as error:
        print('rejected: ' + str(error), file=sys.stderr)
        sys.exit(2)
    print(json.dumps(result, indent=2, sort_keys=True))
    sys.exit(0)

assert Path.cwd() == ROOT
assert call(['git', 'rev-parse', '--show-toplevel']).strip() == str(ROOT)
assert not SCRATCH.exists() and not SCRATCH.is_symlink()
call(['git', 'check-ignore', str(SCRATCH)])
protected = {}
for directory in [PLAN / 'artifacts/A2/native-startup-authority-detail', OLD, PEER, AUTHOR]:
    for p in sorted(directory.rglob('*')):
        if p.is_file():
            protected[str(p.relative_to(ROOT))] = sha(p.read_bytes())
for name in ['A2-native-startup-authority-whitelist-correction.md',
             'A2-native-startup-authority-whitelist-correction-lease.json',
             'A2-native-startup-authority-detail-correction-recheck.md']:
    p = PLAN / 'execution' / name
    protected[str(p.relative_to(ROOT))] = sha(p.read_bytes())
write('protected-inputs-before.json', protected)
pins = {'prepare-context.py': '284583db32a2fc696f77ece53f71f04b0e26428994918a8486b906aa7ab2fcde',
        'Dockerfile.proposed': '96d3d2f91a6dea255be5c742100745a485abf2d6015e22d311c67fca65ff23c0',
        'build-extensions.sh': '5d86b2320ae1244d802496f45a9f2c7f68a880085f2b46575da9487b7a134cce'}
for name, digest in pins.items():
    assert sha((AUTHOR / name).read_bytes()) == digest
for name in ['Dockerfile.proposed', 'build-extensions.sh']:
    assert (AUTHOR / name).read_bytes() == (OLD / name).read_bytes()
old = (OLD / 'prepare-context.py').read_text()
new = (AUTHOR / 'prepare-context.py').read_text()
assert sha(old.encode()) == 'efdf20e014a3c48aa7af511cf3685e31af36f12b2fc598ccb30e6d000394c182'
before = old[old.index('    # Each admitted file'):old.index('    return files')]
after = new[new.index("    # Moby's ordered matcher"):new.index('    return files')]
assert old.replace('native-authority-detail-correction-9e6d2a',
                   'native-authority-whitelist-correction-31e7c4').replace(before, after) == new
write('scope-check.json', {'only_scratch_and_whitelist_changed': True,
                          'recipe_helper_byte_identical': True, 'pins': pins})
reference = json.loads((AUTHOR / 'context-inventory.json').read_text())
assert sha((AUTHOR / 'context-inventory.json').read_bytes()) == '769f27374fb82bd770a1ffe1212fb4bb06f18e0169f899b6019a834889bbb71e'
assert sha(json.dumps(reference['inventory'], sort_keys=True).encode()) == reference['inventory_sha256'] == '1b48dc05b278a4a946283d60549d37e98eb96577d55bd25394943449e8ef2885'
runner = [sys.executable, '-B', str(OUT / 'check-recheck.py')]
try:
    fresh = json.loads(call(runner + ['prepare']))
    repeat = json.loads(call(runner + ['prepare']))
    clean = json.loads(call(runner + ['validate']))
    assert fresh == repeat == clean
    assert fresh['inventory'] == reference['inventory']
    write('fresh-context-receipt.json', fresh)
    actual_rules = (CONTEXT / '.dockerignore').read_bytes()
    assert sha(actual_rules) == next(x['sha256'] for x in fresh['inventory'] if x['path'] == '.dockerignore')
    assert actual_rules == (AUTHOR / 'dockerignore-fixed-fixture.source').read_bytes()
    (OUT / 'dockerignore-actual-generated.source').write_bytes(actual_rules)
    files = [x['path'] for x in fresh['inventory'] if x['type'] == 'regular_file']
    dirs = [x['path'] for x in fresh['inventory'] if x['type'] == 'directory']
    assert len(files) == 24 and len(dirs) == 2
    extras = ['inputs/owner.php', 'inputs/conf.d/extra.ini', 'inputs/subdirectory/owner.php',
              'inputs/conf.d/nested/owner.php', 'inputs/arbitrary', 'inputs/subdirectory',
              'inputs/conf.d/nested', 'unexpected.php', 'other/owner.php',
              'inputs/php-8.5.8.tar.xz/owner.php', 'inputs/conf.d/docker-php-ext-gd.ini/owner.php',
              'inputs/conf.d/a/b/c/owner.php', 'Dockerfile/a/b', '.dockerignore/a/b',
              'inputs/build-extensions.sh/a/b', 'inputs/composer.phar/deeper/file',
              'unknown-root/a/b/c', 'inputs2', 'inputs2/conf.d/extra.ini']
    cases = [{'path': x, 'class': 'required_file'} for x in files] + [
        {'path': x, 'class': 'required_directory'} for x in dirs] + [
        {'path': x, 'class': 'extra'} for x in extras]
    write('moby-matcher-cases.json', cases)
    source_receipt = json.loads((PEER / 'moby-source-receipt.json').read_text())
    assert source_receipt['revision'] == '347bb8d8d557f90d1b75cd8bca3c0177f380a979'
    for upstream, retained in [('patternmatcher.go', 'moby-patternmatcher.source'), ('go.mod', 'moby-go-mod.source')]:
        raw = (PEER / retained).read_bytes()
        assert sha(raw) == source_receipt['files'][upstream]['sha256']
        (OUT / retained).write_bytes(raw)
    write('moby-source-receipt.json', source_receipt)
    program = '''package main
import (
 "encoding/json"
 "fmt"
 "os"
 "path/filepath"
 "strings"
 pm "github.com/moby/patternmatcher"
)
type Case struct { Path string `json:"path"`; Class string `json:"class"` }
type Result struct { Path string `json:"path"`; Class string `json:"class"`; Direct bool `json:"MatchesOrParentMatches_ignored"`; Parents bool `json:"MatchesUsingParentResults_ignored"` }
func main() {
 raw, err := os.ReadFile(os.Args[1]); if err != nil { panic(err) }
 var cases []Case; if err = json.Unmarshal(raw, &cases); err != nil { panic(err) }
 rules, err := os.ReadFile(os.Args[2]); if err != nil { panic(err) }
 results := []Result{}
 for _, c := range cases {
  direct, err := pm.New(strings.Split(string(rules), "\\n")); if err != nil { panic(err) }
  parents, err := pm.New(strings.Split(string(rules), "\\n")); if err != nil { panic(err) }
  a, err := direct.MatchesOrParentMatches(c.Path); if err != nil { panic(err) }
  info := pm.MatchInfo{}
  components := strings.Split(filepath.ToSlash(filepath.Dir(c.Path)), "/")
  for i := range components {
   parent := strings.Join(components[:i+1], "/"); if parent == "." { continue }
   _, next, err := parents.MatchesUsingParentResults(parent, info); if err != nil { panic(err) }; info = next
  }
  b, _, err := parents.MatchesUsingParentResults(c.Path, info); if err != nil { panic(err) }
  expected := c.Class == "extra"
  if a != expected || b != expected { panic("whitelist defect: " + c.Path) }
  results = append(results, Result{c.Path,c.Class,a,b})
 }
 encoded, err := json.MarshalIndent(results, "", "  "); if err != nil { panic(err) }; fmt.Println(string(encoded))
}
'''
    (OUT / 'moby-matcher-program.go.source').write_text(program)
    for directory in ['cache', 'modcache', 'gopath', 'tmp', 'gotmp', 'module/cmd/peer']:
        (SCRATCH / directory).mkdir(parents=True, exist_ok=True)
    (SCRATCH / 'module/patternmatcher.go').write_bytes((OUT / 'moby-patternmatcher.source').read_bytes())
    (SCRATCH / 'module/go.mod').write_bytes((OUT / 'moby-go-mod.source').read_bytes())
    (SCRATCH / 'module/cmd/peer/main.go').write_text(program)
    environment = {'PATH': '/usr/bin:/bin', 'GOCACHE': str(SCRATCH / 'cache'),
                   'GOMODCACHE': str(SCRATCH / 'modcache'), 'GOPATH': str(SCRATCH / 'gopath'),
                   'TMPDIR': str(SCRATCH / 'tmp'), 'GOTMPDIR': str(SCRATCH / 'gotmp'),
                   'GOTOOLCHAIN': 'local', 'GOENV': 'off', 'GOWORK': 'off',
                   'GOPROXY': 'off', 'GOSUMDB': 'off', 'CGO_ENABLED': '0'}
    call(['go', 'version'], cwd=SCRATCH / 'module', env=environment)
    observed = json.loads(call(['go', 'run', './cmd/peer', str(OUT / 'moby-matcher-cases.json'),
                               str(CONTEXT / '.dockerignore')], cwd=SCRATCH / 'module', env=environment))
    write('moby-matcher-results.json', observed)
    # Both preparation and immediate validation must reject each dirty state.
    def reject():
        call(runner + ['prepare'], expected=2)
        call(runner + ['validate'], expected=2)
    fake_source = CONTEXT / 'inputs/owner.php'
    fake_source.write_bytes(b'<?php /* inert; never executed */\n')
    forged_inventory = sorted(fresh['inventory'] + [{'path': 'inputs/owner.php', 'type': 'regular_file',
                             'sha256': sha(fake_source.read_bytes())}], key=lambda x: x['path'])
    forged = dict(fresh, inventory=forged_inventory, source_free=True,
                  inventory_sha256=sha(json.dumps(forged_inventory, sort_keys=True).encode()))
    write('forged-caller-receipt.json', forged)
    reject()
    assert fake_source.exists()  # rejection never cleans a caller's contaminant
    fake_source.unlink()
    # Receipt assertions are not input authority: clean validation derives trusted inventory.
    assert json.loads(call(runner + ['validate']))['inventory'] == fresh['inventory']
    extra_dir = CONTEXT / 'inputs/conf.d/unknown'
    extra_dir.mkdir()
    reject()
    extra_dir.rmdir()
    target = CONTEXT / 'Dockerfile'
    original = target.read_bytes()
    target.write_bytes(original + b'\n# corrupt\n')
    reject()
    target.write_bytes(original)
    target.unlink()
    target.symlink_to('inputs/build-extensions.sh')
    reject()
    target.unlink()
    target.mkdir()
    reject()
    target.rmdir()
    target.write_bytes(original)
    assert json.loads(call(runner + ['validate'])) == fresh
    # Hash checks of read-only sources cannot be replaced by a caller's rehashed receipt.
    m = load_preparer()
    corrupt_input = SCRATCH / 'corrupt-input'
    corrupt_input.write_bytes(b'corrupt archive fixture; never parsed')
    try:
        m.regular_bytes(corrupt_input, m.DOWNLOADS[0][2])
    except ValueError as error:
        assert 'hash mismatch' in str(error)
    else:
        raise AssertionError('source hash guard accepted fake source')
    write('controls.json', {'dirty_states': ['fake_owner_source_rehashed_caller_receipt', 'extra_directory',
                                           'recipe_byte_drift', 'required_file_symlink', 'required_file_directory'],
                            'both_prepare_and_validate_reject': True,
                            'caller_receipt_not_authority': True, 'source_hash_guard_rejects': True})
finally:
    if SCRATCH.is_dir() and not SCRATCH.is_symlink():
        shutil.rmtree(SCRATCH)
    assert not SCRATCH.exists() and not SCRATCH.is_symlink()
    write('cleanup.json', {'exact_scratch_removed': str(SCRATCH.relative_to(ROOT)), 'absent': True,
                          'no_symlink': True})
    write('commands.json', COMMANDS)
after_protected = {name: sha((ROOT / name).read_bytes()) for name in protected}
assert after_protected == protected
write('protected-inputs-after.json', after_protected)
write('suite-result.json', {'status': 'PASS_BOUNDED_EXACT_WHITELIST', 'matcher_cases': len(cases),
                            'required_files': len(files), 'required_directories': len(dirs),
                            'extras_denied_both_APIs': len(extras), 'new_extra_cases': len(extras) - 11,
                            'commands_total': len(COMMANDS), 'exit_codes': [c['exit'] for c in COMMANDS],
                            'protected_input_hashes_unchanged': len(protected),
                            'inventory_digest': fresh['inventory_sha256'],
                            'author_receipt_file_sha256': sha((AUTHOR / 'context-inventory.json').read_bytes()),
                            'actual_generated_dockerignore_sha256': sha(actual_rules),
                            'native_build_lease': 'HELD', 'native_source_A2_acceptance': False})
print((OUT / 'suite-result.json').read_text())
