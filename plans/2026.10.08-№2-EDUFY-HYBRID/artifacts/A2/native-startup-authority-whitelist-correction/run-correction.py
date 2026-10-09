#!/usr/bin/env python3
"""Finite owned context and actual pinned Moby whitelist verification."""
import hashlib, json, os, shutil, subprocess
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy')
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT=PLAN/'artifacts/A2/native-startup-authority-whitelist-correction'
SCRATCH=ROOT/'storage/hybrid/native-authority-whitelist-correction-31e7c4'
PREP=OUT/'prepare-context.py'
assert Path.cwd()==ROOT
assert not SCRATCH.exists() and not SCRATCH.is_symlink()
assert subprocess.run(['git','check-ignore',str(SCRATCH)],cwd=ROOT,capture_output=True).returncode==0
commands=[]
def run(argv, cwd=ROOT, env=None, expected=0):
    p=subprocess.run(argv,cwd=cwd,env=env,text=True,capture_output=True)
    commands.append({'argv':list(map(str,argv)),'cwd':str(cwd),'exit':p.returncode,'expected_exit':expected,'stdout':p.stdout,'stderr':p.stderr})
    assert p.returncode==expected, (argv,p.returncode,p.stderr)
    return p
# Fresh preparation and repeat preparation must emit the same complete inventory.
fresh=run(['python3','-B',str(PREP),'prepare'])
receipt=json.loads(fresh.stdout)
context=ROOT/receipt['context']
repeat=run(['python3','-B',str(PREP),'prepare'])
assert json.loads(repeat.stdout)==receipt
run(['python3','-B',str(PREP),'validate'])
# Prebuild boundary rejects contamination, byte changes, and a non-regular file.
extra=context/'inputs/owner.php'; extra.write_text('<?php // fixture\n')
run(['python3','-B',str(PREP),'validate'],expected=2); extra.unlink()
dockerfile=context/'Dockerfile'; raw=dockerfile.read_bytes(); dockerfile.write_bytes(raw+b'\ncorrupt\n')
run(['python3','-B',str(PREP),'validate'],expected=2); dockerfile.write_bytes(raw)
dockerfile.unlink(); dockerfile.symlink_to(OUT/'Dockerfile.proposed')
run(['python3','-B',str(PREP),'validate'],expected=2); dockerfile.unlink(); dockerfile.write_bytes(raw)
run(['python3','-B',str(PREP),'validate'])
# Copy candidate rules and evaluate the complete 37-case fixture in actual Moby v0.6.0.
patterns=(context/'.dockerignore').read_bytes()
(OUT/'dockerignore-observed.source').write_bytes((PLAN/'artifacts/A2/native-startup-authority-detail-correction-recheck/dockerignore-observed.source').read_bytes())
(OUT/'dockerignore-fixed-fixture.source').write_bytes(patterns)
(OUT/'dockerignore-directory-only-fixture.source').write_bytes((PLAN/'artifacts/A2/native-startup-authority-detail-correction-recheck/dockerignore-directory-only-fixture.source').read_bytes())
module=SCRATCH/'module'; (module/'cmd/peer').mkdir(parents=True)
for d in ['cache','modcache','gopath','tmp','gotmp']:(SCRATCH/d).mkdir(parents=True)
(module/'patternmatcher.go').write_bytes((OUT/'moby-patternmatcher.source').read_bytes())
(module/'go.mod').write_bytes((OUT/'moby-go-mod.source').read_bytes())
(module/'cmd/peer/main.go').write_bytes((OUT/'moby-matcher-program.go.source').read_bytes())
env={'PATH':'/usr/bin:/bin','GOCACHE':str(SCRATCH/'cache'),'GOMODCACHE':str(SCRATCH/'modcache'),'GOPATH':str(SCRATCH/'gopath'),'TMPDIR':str(SCRATCH/'tmp'),'GOTMPDIR':str(SCRATCH/'gotmp'),'GOTOOLCHAIN':'local','GOENV':'off','GOWORK':'off','GOPROXY':'off','GOSUMDB':'off','CGO_ENABLED':'0'}
run(['go','version'],cwd=module,env=env)
matcher=run(['go','run','./cmd/peer',str(OUT/'moby-matcher-cases.json'),str(OUT/'dockerignore-observed.source'),str(OUT/'dockerignore-fixed-fixture.source'),str(OUT/'dockerignore-directory-only-fixture.source')],cwd=module,env=env)
results=json.loads(matcher.stdout)
proposed=results['proposed_owned_fixture']
assert len(proposed)==37
assert sum(x['class']=='required_file' for x in proposed)==24
assert sum(x['class']=='required_directory' for x in proposed)==2
assert sum(x['class']=='extra' and x['MatchesOrParentMatches_ignored'] and x['MatchesUsingParentResults_ignored'] for x in proposed)==11
assert all(x['MatchesOrParentMatches_ignored']==(x['class']=='extra') and x['MatchesUsingParentResults_ignored']==(x['class']=='extra') for x in proposed)
(OUT/'moby-matcher-results.json').write_text(json.dumps(results,indent=2,sort_keys=True)+'\n')
# Preserve exact invocations and hashes for the report/readback.
(OUT/'commands.json').write_text(json.dumps(commands,indent=2,sort_keys=True)+'\n')
print(json.dumps({'status':'WHITELIST_REPAIRED_AND_PINNED_MOBY_PASS','commands':len(commands),'context':receipt['context'],'inventory_sha256':receipt['inventory_sha256'],'moby_cases':len(proposed),'required_files_admitted':24,'required_directories_admitted':2,'extras_denied':11,'scratch':str(SCRATCH)},sort_keys=True))
finally_cleanup=False
try:
    pass
finally:
    if SCRATCH.exists() and not SCRATCH.is_symlink(): shutil.rmtree(SCRATCH)
    assert not SCRATCH.exists() and not SCRATCH.is_symlink()
