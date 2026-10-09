#!/usr/bin/env python3
import ast, copy, hashlib, importlib.util, json, subprocess
from pathlib import Path
from unittest.mock import patch
ROOT=Path('/home/vostrikov/projects/edufy')
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
ART=PLAN/'artifacts/A2/native-immutable-frontend-review/completed-run'
ART.mkdir(exist_ok=False)
AUTHOR=PLAN/'artifacts/A2/native-sourcefree-build-final'
SCRATCH=ROOT/'storage/hybrid/native-immutable-frontend-review-20261009-17fc2e'
RESULTS=[]
def sha(p): return hashlib.sha256(p.read_bytes()).hexdigest()
def save(n,d): (ART/n).write_text(json.dumps(d,indent=2,sort_keys=True)+'\n')
def check(n,a):
 assert a,n
 RESULTS.append({'check':n,'result':'PASS'})
def reject(n,f):
 try: f()
 except (ValueError,KeyError,OSError) as e: RESULTS.append({'check':n,'result':'REJECTED','reason':str(e)}); return
 raise AssertionError('accepted substitution: '+n)
def protected():
 out={}
 for lane in ['native-sourcefree-build-implementation','native-build-controls-correction','native-build-controls-correction-recheck','native-sourcefree-build-final']:
  base=PLAN/'artifacts/A2'/lane
  for p in base.rglob('*'):
   if p.is_file(): out[str(p.relative_to(ROOT))]=sha(p)
 for p in list(PINS)+['architecture/authority/php-cli-startup-v1.json','scripts/hybrid/artifacts.py','scripts/hybrid/primary-launch.py','architecture/manifests/launches.json','execution/A2-native-sourcefree-build-source-lease.json']:
  f=ROOT/p if not p.startswith('execution/') else PLAN/p
  if f.is_file(): out[str(f.relative_to(ROOT))]=sha(f)
 return out
PINS=json.loads((AUTHOR/'frontend-frozen-code.json').read_text())
check('CWD',Path.cwd()==ROOT)
AUTH={'execution/A2-native-sourcefree-build-final.md':'7cddfdab796658517a92e81790985807696f3416080f8a1dd04b8c202f518f83','artifacts/A2/native-sourcefree-build-final/frontend-terminal-result.json':'f18a586d5571c445925bff2a08bbbb47bd2569ee1723e1a799961f5472ca9298','artifacts/A2/native-sourcefree-build-final/frontend-evidence-index.json':'1a6798a75ac5bc06f72a63a646a57cfb92011581ee12a3b39bcd099dad1e752b'}
for p,h in AUTH.items(): check('authenticate '+p,sha(PLAN/p)==h)
index=json.loads((AUTHOR/'frontend-evidence-index.json').read_text())
check('1228 author indexed bytes',len(index)==1228 and all(sha(AUTHOR/p)==h for p,h in index.items()))
for p,h in PINS.items(): check('frozen current/copy '+p,sha(ROOT/p)==h and sha(AUTHOR/'frontend-frozen-source'/p)==h)
for lane,n,name in [('native-sourcefree-build-implementation',224,'checkpoint-evidence-index.json'),('native-build-controls-correction',682,'evidence-index.json'),('native-build-controls-correction-recheck',416,'evidence-index.json')]:
 base=PLAN/'artifacts/A2'/lane; idx=json.loads((base/name).read_text()); check('old immutable '+lane,len(idx)==n and all(sha(base/p)==h for p,h in idx.items()))
before=protected(); save('protected-before.json',before)
spec=importlib.util.spec_from_file_location('peer_native',ROOT/'scripts/hybrid/build-native-authority.py'); b=importlib.util.module_from_spec(spec); spec.loader.exec_module(b)
# Preserve author SCRATCH/ENV as read paths. Disable its idempotent directory/config
# initializer; redirect EVERY save and all real host command outputs to reviewer ART.
b.init=lambda:None
b.ART=ART
(ART/'official-base').mkdir(exist_ok=True)
for n in ['manifest.json','config.json','acquisition.json']:(ART/'official-base'/n).write_bytes((AUTHOR/'official-base'/n).read_bytes())
for n in ['tmp','home']:(SCRATCH/n).mkdir(exist_ok=True)
REPLAYS=[]; HOST=[]
def command(label,argv,timeout=120,allow_failure=False):
 d=ART/'commands'/label; d.mkdir(parents=True,exist_ok=False)
 if argv[0]=='docker':
  # Only replay exactly authenticated prior inspection responses, never invoke Docker.
  old=AUTHOR/'commands'/label
  c=json.loads((old/'command.json').read_text())
  assert argv==c['argv'] and c['exit_code']==0
  assert ('inspect' in argv) and 'build' not in argv
  raw=(old/'stdout').read_bytes(); err=(old/'stderr').read_bytes(); code=0
  record={'argv':argv,'mode':'authenticated retained exact-owned inspection replay','original_command_sha256':sha(old/'command.json'),'stdout_sha256':sha(old/'stdout')}
  REPLAYS.append(record)
 else:
  assert argv[0] in ['gpgv','/usr/lib/apt/apt-helper','dpkg-deb'],argv
  env=dict(b.ENV,HOME=str(SCRATCH/'home'),TMPDIR=str(SCRATCH/'tmp'))
  r=subprocess.run(argv,cwd=ROOT,env=env,capture_output=True,timeout=timeout)
  raw,err,code=r.stdout,r.stderr,r.returncode
  record={'argv':argv,'mode':'actual reviewer host read-only validation','environment':env,'exit_code':code}
  HOST.append(record)
 (d/'stdout').write_bytes(raw); (d/'stderr').write_bytes(err); (d/'command.json').write_text(json.dumps(record,indent=2)+'\n')
 assert code==0,(argv,code)
 return code,raw
b.command=command
original=b.context(original=True); consumer=b.context()
check('original and consumer contexts distinct',original['context']!=consumer['context'])
a={x['path']:x for x in original['inventory']}; c={x['path']:x for x in consumer['inventory']}
check('24 context files only recipe differs',sum(v['type']=='regular_file' for v in a.values())==24 and set(a)==set(c) and [p for p in a if a[p]!=c[p]]==['Dockerfile'])
check('16 INIs retained',sum(p.startswith('inputs/conf.d/') for p in a)==16)
check('exact derived recipe and native suffix',b.read(b.RECIPE)==b.frontend_recipe() and b.read(b.RECIPE).split(b'FROM acquisition-import AS native-build\n')[1]==b.read(b.ORIGINAL_RECIPE).split(b'FROM acquisition AS native-build\n')[1])
save('context-checks.json',{'original':original,'consumer':consumer})
# Full actual signed/base/rootfs/OCI/provenance rederivation; exact-owned Docker
# inspection/history responses authenticated above are explicitly replayed.
b.native_gate('frontend-native-entry-real',consumer)
check('genuine host native gate with authenticated inspections replay',True)
binding=b.oci(b.FRONTEND_PROBE/'oci'); projected=b.layer_inventory(b.FRONTEND_PROBE/'oci',binding['manifest']); local=b.read(b.FRONTEND_PROBE/'rootfs/provenance.json')
check('exact imported manifest config18layers',binding['oci_manifest_sha256']==b.ACQUISITION_MANIFEST and binding['oci_config_sha256']==b.ACQUISITION_CONFIG and len(binding['computed_diff_ids'])==18)
result=b.local_provenance(local,projected,binding,import_only=True)
check('9192 subject hashes exact predicates zero exemption',result['subject_count']==9192 and result['derived_only_difference'] is None)
save('actual-import-binding.json',{'source':b.frontend_source(binding),'local_provenance':result,'computed_diff_ids':binding['computed_diff_ids']})
def definition(x):return x['attestation']['predicate']['buildDefinition']
for name,mut in [
 ('wrong immutable digest',lambda d:d['internalParameters']['buildConfig']['llbDefinition'][0]['op']['Op']['source'].update(identifier='oci-layout://docker.io/library/acquisition-input@sha256:'+'0'*64)),
 ('invalid OCI store',lambda d:d['internalParameters']['buildConfig']['llbDefinition'][0]['op']['Op']['source']['attrs'].update({'oci.store':'../foreign'})),
 ('valid different store without forwarding',lambda d:d['internalParameters']['buildConfig']['llbDefinition'][0]['op']['Op']['source']['attrs'].update({'oci.store':'b'*25})),
 ('forwarded network',lambda d:d['externalParameters']['request']['args'].update({'force-network-mode':'host'})),
 ('forwarded context',lambda d:d['externalParameters']['request']['args'].update({'context:acquisition-input':'oci-layout://foreign@sha256:'+b.ACQUISITION_MANIFEST})),
 ('forwarded target',lambda d:d['externalParameters']['request']['args'].update({'target':'cli-candidate'})),
 ('extra material',lambda d:d['resolvedDependencies'].append(copy.deepcopy(d['resolvedDependencies'][0]))),
 ('extra exec',lambda d:d['internalParameters']['buildConfig']['llbDefinition'].append({'id':'step99','op':{'Op':{'exec':{}}}}))]:
 x=copy.deepcopy(binding);mut(definition(x));reject(name,lambda x=x:b.frontend_source(x))
x=b.parse_json(local); x['predicate']['runDetails']['metadata']['buildkit_metadata']['layers'].pop('step0:0')
reject('import predicate exemption',lambda:b.local_provenance(json.dumps(x).encode(),projected,binding,import_only=True))
consumed=json.loads((ART/'frontend-native-entry-real-consumed/verified-acquisition.json').read_text());metadata=b.parse_json(b.read(b.FRONTEND_PROBE/'metadata.json'))
x=copy.deepcopy(metadata);x['containerimage.descriptor']['digest']='sha256:'+'0'*64
with patch.object(b,'command') as sentinel:
 reject('wrong output wrapper before any command',lambda:b.verify_frontend_consumption(consumed,x,'bad-wrapper'));check('wrong wrapper no command',not sentinel.called)
history=json.loads((AUTHOR/'commands/frontend-native-entry-real-frontend-history/stdout').read_text())
for name,mut in [('live network empty',lambda h:h.update(Config={})),('live named context digest',lambda h:h['NamedContexts'][0].update(Value='oci-layout://foreign@sha256:'+b.ACQUISITION_MANIFEST)),('live material digest',lambda h:h['Materials'][0].update(Digests=['sha256:'+'0'*64])),('live wrapper attachment',lambda h:h['Attachments'][0].update(Digest='sha256:'+'0'*64))]:
 h=copy.deepcopy(history);mut(h)
 with patch.object(b,'command',return_value=(0,json.dumps(h).encode())):reject(name,lambda:b.verify_frontend_consumption(consumed,metadata,'inert-history'))
# Pure before-command controls; no author context or output is modified.
with patch.object(b,'command') as sentinel:
 reject('consumer cannot claim original acquired context',lambda:b.validate_acquisition('acquisition','bad-original',consumer))
 for target,network,extra in [('native-build','none',None),('cli-candidate','default',None),('cli-candidate','none',['--build-context','foreign=oci-layout://foreign'])]:
  reject('route denied '+target+' '+network+' '+str(extra),lambda target=target,network=network,extra=extra:b.build('peer-denied',target,network,extra=extra))
 check('all denied routes before command',not sentinel.called)
fake=SCRATCH/'Dockerfile';fake.write_bytes(b.frontend_recipe()+b'\nRUN echo injected\n')
with patch.object(b,'RECIPE',fake),patch.object(b,'command') as sentinel:
 reject('changed native suffix before command',lambda:b.build('peer-denied','cli-candidate','none'));check('changed suffix no command',not sentinel.called)
# Explicit inert argv fixture writes only reviewer-owned outputs; no gate or build executed.
events=[];captured=[]
def inert_cmd(label,argv,**kw):events.append('command');captured.append(argv);return 0,b''
with patch.object(b,'SCRATCH',SCRATCH),patch.object(b,'context',return_value=consumer),patch.object(b,'native_gate',side_effect=lambda *args:events.append('gate')),patch.object(b,'command',side_effect=inert_cmd):
 b.build('inert-native-completed-run','cli-candidate','none')
argv=captured[0]
check('inert gate precedes immutable native argv',events==['gate','command'] and argv[argv.index('--builder')+1]==b.BUILDER and argv[argv.index('--build-context')+1]==b.FRONTEND_INPUT and '--network=none' in argv and argv[argv.index('--no-cache-filter')+1]=='native-build,cli-candidate' and argv[-1]==str(b.FRONTEND_CONTEXT))
save('inert-native-argv.json',{'scope':'synthetic gate/command fixture; NO actual native build','events':events,'argv':argv})
# A genuine missing-proof gate must fail before any native command. Heavy unchanged
# validators are replaced only for this conditional-flow control, explicitly labelled.
with patch.object(b,'context',side_effect=lambda **kw:original if kw.get('original') else consumer),patch.object(b,'validate_acquisition',return_value={}),patch.object(b,'verify_builder',return_value={}),patch.object(b,'FRONTEND_PROBE',SCRATCH/'absent-proof'),patch.object(b,'command') as sentinel:
 reject('missing consumption proof before native command inert prerequisites',lambda:b.build('peer-denied','cli-candidate','none'));check('missing consumption no command',not sentinel.called)
miss=json.loads((AUTHOR/'commands/offline-cache-probe/command.json').read_text()); imp=json.loads((AUTHOR/'commands/acquisition-import-probe/command.json').read_text())
check('retained actual offline miss exit1 then import-only exit0',miss['exit_code']==1 and imp['exit_code']==0 and miss['argv'][miss['argv'].index('--target')+1]=='acquisition' and imp['argv'][imp['argv'].index('--target')+1]=='acquisition-import')
check('actual import CLI exact transport',imp['argv'][imp['argv'].index('--build-context')+1]==b.FRONTEND_INPUT)
check('retained failure has snapshot DNS and exact guard',b"Temporary failure resolving 'snapshot.debian.org'" in (AUTHOR/'commands/offline-cache-probe/stderr').read_bytes())
for p in ['scripts/hybrid/build-native-authority.py','scripts/hybrid/test-native-build-record.py']:ast.parse((ROOT/p).read_text())
check('changed Python AST valid',True)
after=protected();save('protected-after.json',after);check('all protected native/oldproof/source bytes unchanged',before==after)
save('checks.json',RESULTS);save('command-modes.json',{'actual_host_commands':HOST,'authenticated_inspection_replays':REPLAYS,'no_Docker_network_native_PHP_DB_executed':True})
print(json.dumps({'checks':len(RESULTS),'rejected':sum(r['result']=='REJECTED' for r in RESULTS),'host':len(HOST),'inspection_replays':len(REPLAYS),'protected':len(before)},indent=2))
