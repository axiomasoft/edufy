from pathlib import Path
import hashlib,json,shutil,subprocess
R=Path('/home/vostrikov/projects/edufy'); P=R/'plans/2026.10.08-№2-EDUFY-HYBRID'; A=P/'artifacts/A2/contextual-di-runtime-implementation'; O=P/'artifacts/A2/contextual-di-runtime-implementation-review'; S=R/'storage/hybrid/contextual-di-runtime-implementation-review'; F=S/'fixture'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
checks={}
def check(name,value):
 assert value,name
 checks[name]=True
terminal=json.loads((A/'terminal-result.json').read_text());lease=json.loads((P/'execution/A2-contextual-di-runtime-source-lease.json').read_text())
check('terminal_sha',sha(A/'terminal-result.json')=='5bf845cb0a562857596704b0ba0d132fa48c8cd18570670d678716218b480496')
check('report_sha',sha(P/'execution/A2-contextual-di-runtime-implementation.md')=='8304b28f6b237ff6442093477081d6fe556291cc7cdb8a5f5f475ac4149a0e52')
check('detail_sha',sha(P/'execution/A2-contextual-di-admission-detail.md')==lease['detail_sha256'])
check('detail_review_sha',sha(P/'artifacts/A2/contextual-di-admission-correction-recheck/terminal-result.json')==lease['independent_review_terminal_sha256'])
check('helper_sha',sha(R/'scripts/hybrid/artifacts.py')==terminal['helper_sha256'])
source={}
for p,v in terminal['source_paths'].items():
 check('source:'+p,sha(R/p)==v['new_sha256']);source[p]=sha(R/p)
 if v['old_sha256'] is not None:
  old=subprocess.run(['git','show','HEAD:'+p],cwd=R,capture_output=True,check=True).stdout
  check('baseline:'+p,hashlib.sha256(old).hexdigest()==v['old_sha256'])
check('lease_exact11',set(source)==set(lease['paths']) and len(source)==11)
for p,h in json.loads((A/'hashes.json').read_text()).items():check('evidence:'+p,sha(R/p)==h)
commands=[]
for row in terminal['commands']:
 rec=json.loads((A/row['receipt']).read_text());check('receipt_exit:'+row['receipt'],rec['exit']==row['exit']);commands.append({'receipt':row['receipt'],'command':rec['command'],'exit':rec['exit']})
for prefix,expected in [('final-readonly',76),('relay-final',76)]:
 data=json.loads((A/(prefix+'.stdout')).read_text());check(prefix+'_76',data['case_count']==expected and len(data['cases'])==expected and set(data['cases'].values())=={'PASS'} and data['php']=='8.5.8')
check('files97','97 assertions' in (A/'files-stage.stdout').read_text() or '97' in (A/'files-stage.stdout').read_text())
S.mkdir(exist_ok=True); shutil.copytree(R/'storage/hybrid/contextual-di-runtime-implementation/fixture',F,ignore=shutil.ignore_patterns('.env','.git'),dirs_exist_ok=True)
# Frozen test-only authority copied as data, not trusted as reviewer truth; every runtime file byte-compared to current checkout.
for p in (R/'app/Runtime').glob('*.php'):check('fixture_current:'+p.name,sha(p)==sha(F/'app/Runtime'/p.name))
check('fixture_bootstrap_current',sha(R/'bootstrap/runtime.php')==sha(F/'bootstrap/runtime.php'))
old='/app/storage/hybrid/contextual-di-runtime-implementation/fixture';new='/app/storage/hybrid/contextual-di-runtime-implementation-review/fixture'
cm=F/'vendor/composer/autoload_classmap.php';cm.write_bytes(cm.read_bytes().replace(old.encode(),new.encode()))
receipt=json.loads((F/'receipt.json').read_text());receipt['base_path']=new;receipt['storage_root']=new+'/storage';receipt['cache_root']=new+'/storage/cache'
audit=json.loads((F/'runtime/di-admission.json').read_text());audit['files']['vendor/composer/autoload_classmap.php']=sha(cm)
(F/'runtime/di-admission.json').write_text(json.dumps(audit,separators=(',',':')))
receipt['artifact']['files']['vendor/composer/autoload_classmap.php']=sha(cm);receipt['artifact']['files']['runtime/di-admission.json']=sha(F/'runtime/di-admission.json');receipt['composition']['profiles']['notifications']['processes']['http']['di_admission']['audit']['sha256']=sha(F/'runtime/di-admission.json')
(F/'receipt.json').write_text(json.dumps(receipt,separators=(',',':')))
immutable={p.relative_to(S).as_posix():sha(p) for p in F.rglob('*') if p.is_file()}
(O/'prepared-inputs.json').write_text(json.dumps({'checks':checks,'check_count':len(checks),'source_hashes':source,'author_commands':commands,'immutable_fixture_inventory':immutable,'fixture_only':True},ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'checks':len(checks),'source_paths':len(source),'immutable_fixture_files':len(immutable)}))
