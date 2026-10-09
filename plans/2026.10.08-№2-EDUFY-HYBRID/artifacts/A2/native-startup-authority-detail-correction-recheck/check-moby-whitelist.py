#!/usr/bin/env python3
"""Run genuine pinned Moby matcher on inert pathnames; no Docker/build."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-startup-authority-detail-correction-recheck'
AUTHOR = PLAN / 'artifacts/A2/native-startup-authority-detail-correction'
SCRATCH = ROOT / 'storage/hybrid/native-detail-moby-peer-47d821'
assert Path.cwd() == ROOT
assert not SCRATCH.exists() and not SCRATCH.is_symlink()
assert subprocess.run(['git', 'check-ignore', str(SCRATCH)], cwd=ROOT, capture_output=True).returncode == 0
receipt = json.loads((OUT / 'moby-source-receipt.json').read_text())
assert receipt['revision'] == '347bb8d8d557f90d1b75cd8bca3c0177f380a979'
for name, local in [('patternmatcher.go', 'moby-patternmatcher.source'), ('go.mod', 'moby-go-mod.source')]:
    assert hashlib.sha256((OUT / local).read_bytes()).hexdigest() == receipt['files'][name]['sha256']
spec = importlib.util.spec_from_file_location('exact_preparer', AUTHOR / 'prepare-context.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
exact = module.expected_files()
observed = exact['.dockerignore']
reference = json.loads((AUTHOR / 'context-inventory.json').read_text())
assert hashlib.sha256(observed).hexdigest() == next(x['sha256'] for x in reference['inventory'] if x['path'] == '.dockerignore')
(OUT / 'dockerignore-observed.source').write_bytes(observed)
# Proposed owned fixture only: permit traversal directories, re-exclude their
# descendants, and then re-admit each literal file. Production remains read-only.
fixed = '**\n!inputs/\ninputs/**\n!inputs/conf.d/\ninputs/conf.d/**\n' + ''.join('!' + p + '\n' + p + '/**\n' for p in sorted(exact))
(OUT / 'dockerignore-fixed-fixture.source').write_text(fixed)
directory_only = '**\n!inputs/\ninputs/**\n!inputs/conf.d/\ninputs/conf.d/**\n' + ''.join('!' + p + '\n' for p in sorted(exact))
(OUT / 'dockerignore-directory-only-fixture.source').write_text(directory_only)
files = sorted(exact)
directories = ['inputs', 'inputs/conf.d']
extras = ['inputs/owner.php', 'inputs/conf.d/extra.ini', 'inputs/subdirectory/owner.php',
          'inputs/conf.d/nested/owner.php', 'inputs/arbitrary', 'inputs/subdirectory',
          'inputs/conf.d/nested', 'unexpected.php', 'other/owner.php',
          'inputs/php-8.5.8.tar.xz/owner.php', 'inputs/conf.d/docker-php-ext-gd.ini/owner.php']
cases = [{'path': p, 'class': 'required_file'} for p in files] + [
    {'path': p, 'class': 'required_directory'} for p in directories] + [
    {'path': p, 'class': 'extra'} for p in extras]
program = r'''package main
import (
  "encoding/json"
  "fmt"
  "os"
  "path/filepath"
  "strings"
  pm "github.com/moby/patternmatcher"
)
type Case struct { Path string `json:"path"`; Class string `json:"class"` }
type Result struct { Path string `json:"path"`; Class string `json:"class"`; OrParentIgnored bool `json:"MatchesOrParentMatches_ignored"`; UsingParentIgnored bool `json:"MatchesUsingParentResults_ignored"` }
func evaluate(patterns []string, cases []Case) []Result {
  matcher, err := pm.New(patterns); if err != nil { panic(err) }
  matcher2, err := pm.New(patterns); if err != nil { panic(err) }
  result := []Result{}
  for _, item := range cases {
    first, err := matcher.MatchesOrParentMatches(item.Path); if err != nil { panic(err) }
    parent := pm.MatchInfo{}
    components := strings.Split(filepath.ToSlash(filepath.Dir(item.Path)), "/")
    for i := range components {
      path := strings.Join(components[:i+1], "/")
      if path == "." { continue }
      _, next, err := matcher2.MatchesUsingParentResults(path, parent); if err != nil { panic(err) }
      parent = next
    }
    second, _, err := matcher2.MatchesUsingParentResults(item.Path, parent); if err != nil { panic(err) }
    if first != second { panic("API divergence: " + item.Path) }
    result = append(result, Result{item.Path, item.Class, first, second})
  }
  return result
}
func main() {
  raw, err := os.ReadFile(os.Args[1]); if err != nil { panic(err) }
  var cases []Case; if err = json.Unmarshal(raw, &cases); err != nil { panic(err) }
  observed, err := os.ReadFile(os.Args[2]); if err != nil { panic(err) }
  fixed, err := os.ReadFile(os.Args[3]); if err != nil { panic(err) }
  directoryOnly, err := os.ReadFile(os.Args[4]); if err != nil { panic(err) }
  results := map[string][]Result{"observed": evaluate(strings.Split(string(observed), "\n"), cases), "proposed_owned_fixture": evaluate(strings.Split(string(fixed), "\n"), cases), "directory_only_fix_fixture": evaluate(strings.Split(string(directoryOnly), "\n"), cases)}
  for _, r := range results["observed"] {
    if r.Class != "extra" && r.OrParentIgnored { panic("required observed path ignored") }
    if r.Class == "extra" && strings.HasPrefix(r.Path, "inputs/") && r.OrParentIgnored { panic("expected broad descendant inclusion not reproduced") }
    if r.Class == "extra" && !strings.HasPrefix(r.Path, "inputs/") && !r.OrParentIgnored { panic("root exclusion control failed") }
  }
  for _, r := range results["proposed_owned_fixture"] {
    if (r.Class == "extra") != r.OrParentIgnored { panic("fixture fix failed: " + r.Path) }
  }
  for _, r := range results["directory_only_fix_fixture"] {
    fileDescendant := r.Path == "inputs/php-8.5.8.tar.xz/owner.php" || r.Path == "inputs/conf.d/docker-php-ext-gd.ini/owner.php"
    expectedIgnored := r.Class == "extra" && !fileDescendant
    if expectedIgnored != r.OrParentIgnored { panic("directory-only fix residual not reproduced: " + r.Path) }
  }
  encoded, err := json.MarshalIndent(results, "", "  "); if err != nil { panic(err) }
  fmt.Println(string(encoded))
}
'''
(OUT / 'moby-matcher-program.go.source').write_text(program)
(OUT / 'moby-matcher-cases.json').write_text(json.dumps(cases, indent=2) + '\n')
commands = []
try:
    SCRATCH.mkdir(mode=0o700)
    for directory in ['cache', 'modcache', 'gopath', 'tmp', 'gotmp', 'module/cmd/peer']:
        (SCRATCH / directory).mkdir(parents=True, exist_ok=True)
    (SCRATCH / 'module/patternmatcher.go').write_bytes((OUT / 'moby-patternmatcher.source').read_bytes())
    (SCRATCH / 'module/go.mod').write_bytes((OUT / 'moby-go-mod.source').read_bytes())
    (SCRATCH / 'module/cmd/peer/main.go').write_text(program)
    environment = {'PATH': '/usr/bin:/bin', 'GOCACHE': str(SCRATCH / 'cache'),
      'GOMODCACHE': str(SCRATCH / 'modcache'), 'GOPATH': str(SCRATCH / 'gopath'),
      'TMPDIR': str(SCRATCH / 'tmp'), 'GOTMPDIR': str(SCRATCH / 'gotmp'),
      'GOTOOLCHAIN': 'local', 'GOENV': 'off', 'GOWORK': 'off', 'GOPROXY': 'off',
      'GOSUMDB': 'off', 'CGO_ENABLED': '0'}
    for argv in [['go', 'version'], ['go', 'run', './cmd/peer', str(OUT / 'moby-matcher-cases.json'),
                                  str(OUT / 'dockerignore-observed.source'), str(OUT / 'dockerignore-fixed-fixture.source'),
                                  str(OUT / 'dockerignore-directory-only-fixture.source')]]:
        process = subprocess.run(argv, cwd=SCRATCH / 'module', env=environment, text=True, capture_output=True)
        commands.append({'argv': argv, 'cwd': str(SCRATCH / 'module'), 'environment': environment,
                         'exit': process.returncode, 'stdout': process.stdout, 'stderr': process.stderr})
        assert process.returncode == 0, process.stderr
    result = json.loads(commands[-1]['stdout'])
    (OUT / 'moby-matcher-results.json').write_text(json.dumps(result, indent=2, sort_keys=True) + '\n')
finally:
    (OUT / 'moby-matcher-commands.json').write_text(json.dumps(commands, indent=2, sort_keys=True) + '\n')
    if SCRATCH.is_dir() and not SCRATCH.is_symlink():
        shutil.rmtree(SCRATCH)
    assert not SCRATCH.exists() and not SCRATCH.is_symlink()
print(json.dumps({'status': 'REPRODUCED_LA2_D1_EXACT_WHITELIST_DEFECT',
                  'actual_moby_revision': receipt['revision'], 'case_count': len(cases),
                  'unexpected_inputs_descendants_admitted': 9, 'APIs': ['MatchesOrParentMatches', 'MatchesUsingParentResults'],
                  'proposed_fixture_fix_pass': True, 'own_scratch_removed': True}, sort_keys=True))
