#!/usr/bin/env python3
"""Read-only subject checks; dry preparation uses only this review's owned paths."""
import ast, contextlib, hashlib, io, json, re, shutil, subprocess, tarfile
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy')
assert Path.cwd()==ROOT
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
AUTHOR=PLAN/'artifacts/A2/native-startup-authority-detail'
OUT=PLAN/'artifacts/A2/native-startup-authority-detail-review'
SCRATCH=ROOT/'storage/hybrid/native-startup-authority-detail-review-peer'
assert not SCRATCH.exists()
h=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
result={'cwd':str(ROOT),'git_root':subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip(),'commands':[]}
result['author_report_sha256']=h(PLAN/'execution/A2-native-startup-authority-detail.md')
result['author_terminal_sha256']=h(AUTHOR/'terminal-result.json')
assert result['author_report_sha256']=='64d02e544213d02829d9afda7bf342f492de74b21cd20e490f0c035f10602225'
assert result['author_terminal_sha256']=='e0b9ed80380c9ea412b9da1aa829b246c528dc4e312fe439f2e11f3de501051c'
terminal=json.loads((AUTHOR/'terminal-result.json').read_text())
result['author_evidence']={p:{'sha256':h(ROOT/p),'matches':h(ROOT/p)==v} for p,v in terminal['evidence'].items()}
assert all(v['matches'] for v in result['author_evidence'].values())
held=json.loads((AUTHOR/'terminal-checks.json').read_text())['held_subject_hashes']
result['held_subjects_before']={p:h(ROOT/p) for p in held};assert result['held_subjects_before']==held
result['download_bindings']={row['path']:h(ROOT/row['path']) for row in json.loads((AUTHOR/'immutable-downloads.json').read_text()) if 'path' in row}
for row in json.loads((AUTHOR/'immutable-downloads.json').read_text()):
 if 'path' in row:assert result['download_bindings'][row['path']]==row['sha256']
php_archive=ROOT/'storage/hybrid/native-startup-authority-detail/php-8.5.8-tar.source'
redis_archive=ROOT/'storage/hybrid/native-startup-authority-detail/redis-6.3.0-tar.source'
with tarfile.open(php_archive) as tar:
 members={m.name.split('/',1)[1]:m for m in tar.getmembers() if '/' in m.name}
 closure=json.loads((AUTHOR/'module-source-closure.json').read_text())
 count=0
 for module in closure['modules']:
  for name,digest in module['source_files_sha256'].items():
   assert hashlib.sha256(tar.extractfile(members[name]).read()).hexdigest()==digest;count+=1
 index=json.loads((AUTHOR/'startup-hook-index.json').read_text())
 for row in index:assert hashlib.sha256(tar.extractfile(members[row['file']]).read()).hexdigest()==row['sha256']
 result['php_archive_source_closure']={'modules':len(closure['modules']),'file_bindings':count,'hook_index_rows':len(index)}
 for saved,member in [('php-cli.source','sapi/cli/php_cli.c'),('php-main.source','main/main.c'),('php-ini.source','main/php_ini.c'),('zend-startup.source','Zend/zend.c')]:
  assert (AUTHOR/saved).read_bytes()==tar.extractfile(members[member]).read()
 gd=tar.extractfile(members['ext/gd/config.m4']).read().decode()
 result['gd_options_supported']={o:bool(re.search(r'PHP_ARG_WITH\(\['+o+r'\]',gd)) for o in ['freetype','jpeg','webp','avif','xpm']}
 assert all(result['gd_options_supported'].values())
with tarfile.open(redis_archive) as tar:
 members={m.name.split('/',1)[1]:m for m in tar.getmembers() if '/' in m.name}
 redis=tar.extractfile(members['redis.c']).read();assert redis==(AUTHOR/'phpredis.source').read_bytes()
 config=tar.extractfile(members['config.m4']).read().decode()
 result['redis_options_supported']={o:bool(re.search(r'PHP_ARG_(?:WITH|ENABLE)\('+o+r'[,\)]',config)) for o in ['redis','redis-session','redis-json','redis-igbinary','redis-msgpack','redis-lzf','liblzf','redis-zstd','libzstd','redis-lz4','liblz4']}
 assert all(result['redis_options_supported'].values())
 result['redis_minit_followups']={name:hashlib.sha256(tar.extractfile(members[name]).read()).hexdigest() for name in ['redis_array.c','redis_cluster.c','redis_sentinel.c','library.c','redis_session.c','cluster_library.c']}
 for name in ['redis.c','redis_array.c','redis_cluster.c','redis_sentinel.c','library.c']:
  source=tar.extractfile(members[name]).read().decode();lines=source.splitlines()
  result.setdefault('redis_targeted_source_lines',{})[name]=[{'line':i+1,'text':line} for i,line in enumerate(lines) if re.search(r'PHP_MINIT_FUNCTION|redis_random_hex_bytes|php_random_bytes|zend_observer|zend_compile_file|zend_execute_ex',line)]
recipe=(AUTHOR/'Dockerfile.proposed').read_text();assert h(AUTHOR/'Dockerfile.proposed')=='8442c1c72463f82433ac368e1b1de5b6bfaa72eeba0b9d173684ad97fa40668b'
# Parse each RUN's shell syntax without executing it or contacting Docker.
logical=[];current=''
for line in recipe.splitlines():
 if line.startswith('#'):continue
 current+=line.rstrip('\\').strip()+' '
 if not line.endswith('\\'):logical.append(current.strip());current=''
for instruction in logical:
 if instruction.startswith('RUN '):
  shell=re.sub(r'^RUN (?:--network=none )?','',instruction)
  proc=subprocess.run(['sh','-n'],input=shell,text=True,capture_output=True)
  result['commands'].append({'argv':['sh','-n'],'stdin_sha256':hashlib.sha256(shell.encode()).hexdigest(),'exit':proc.returncode,'stderr':proc.stderr})
  assert proc.returncode==0
native=json.loads((PLAN/'artifacts/A2/primary-launch-implementation/native-audit/native-bytes.json').read_text())
audit=json.loads((ROOT/'architecture/authority/php-cli-startup-v1.json').read_text())
result['ini_bindings']={p:hashlib.sha256(native['configuration'][p].encode()).hexdigest() for p in audit['ini_files']};assert result['ini_bindings']==audit['ini_files'];assert len(result['ini_bindings'])==16
result['shared_module_names']=sorted(k for k,v in audit['extensions'].items() if v['binary_path']);assert len(result['shared_module_names'])==12
result['package_closure']=json.loads((AUTHOR/'local-provenance-summary.json').read_text())
assert result['package_closure']['package_count']==73
# Execute the exact preparer's logic with only its OUT and SCRATCH assignments
# relocated; no writes to author's paths. Required inputs are copied, never linked.
SCRATCH.mkdir(parents=True)
try:
 sandbox_out=SCRATCH/'receipts';sandbox_out.mkdir()
 for name in ['php-8.5.8-tar.source','redis-6.3.0-tar.source','composer-2.10.2.source']:
  shutil.copyfile(ROOT/'storage/hybrid/native-startup-authority-detail'/name,SCRATCH/name)
 for name in ['debian-inrelease.source','Dockerfile.proposed']:shutil.copyfile(AUTHOR/name,sandbox_out/name)
 tree=ast.parse((AUTHOR/'prepare-context.py').read_text())
 for node in tree.body:
  if isinstance(node,ast.Assign) and len(node.targets)==1 and isinstance(node.targets[0],ast.Name):
   if node.targets[0].id=='OUT':node.value=ast.parse('Path('+repr(str(sandbox_out))+')',mode='eval').body
   if node.targets[0].id=='SCRATCH':node.value=ast.parse('Path('+repr(str(SCRATCH))+')',mode='eval').body
 code=compile(ast.fix_missing_locations(tree),'relocated-author-prepare-context.py','exec')
 def prepare():
  with contextlib.redirect_stdout(io.StringIO()):exec(code,{})
  return json.loads((sandbox_out/'context-preparation.json').read_text())
 clean=prepare();result['dry_controls']=[{'name':'fresh_expected_context','source_free_claim':clean['source_free'],'ini_files':len(clean['ini_files'])}]
 extra_source=SCRATCH/'build-context/inputs/unlisted-owner.php';extra_source.write_text('<?php /* inert review sentinel */\n')
 dirty=prepare();result['dry_controls'].append({'name':'unlisted_php_input_after_reprepare','unexpected_file_present':extra_source.is_file(),'source_free_claim':dirty['source_free'],'covered_by_dockerignore_inputs_exception':True})
 extra_ini=SCRATCH/'build-context/inputs/conf.d/zz-review-extra.ini';extra_ini.write_text('; inert review sentinel\n')
 dirty=prepare();result['dry_controls'].append({'name':'unlisted_ini_after_reprepare','actual_ini_files':len(list(extra_ini.parent.glob('*.ini'))),'receipt_ini_files':len(dirty['ini_files']),'source_free_claim':dirty['source_free']})
 # Corrupt a required source: the exact expected-input byte check does reject.
 (SCRATCH/'redis-6.3.0-tar.source').write_bytes(b'review-invalid')
 rejected=False
 try:prepare()
 except AssertionError:rejected=True
 assert rejected;result['dry_controls'].append({'name':'required_archive_hash_mismatch','rejected':rejected})
finally:
 shutil.rmtree(SCRATCH)
result['cleanup']={'own_scratch_removed':not SCRATCH.exists(),'containers_created':0,'containers_started':0,'builders_created':0,'native_builds':0,'primary_boots':0,'network_calls':0,'database_access':False,'owner_mounts':0,'ports':0}
result['held_subjects_after']={p:h(ROOT/p) for p in held};assert result['held_subjects_after']==held
result['defects']=['LA2-D1-preparer-does-not-reject-unlisted-context-inputs-or-INI','LA2-D2-recipe-deletes-required-generated-configure-evidence']
(OUT/'checks.json').write_text(json.dumps(result,indent=2,sort_keys=True)+'\n')
print(json.dumps({'author_evidence_verified':len(result['author_evidence']),'php_source_closure':result['php_archive_source_closure'],'dry_controls':result['dry_controls'],'cleanup':result['cleanup']},indent=2))
