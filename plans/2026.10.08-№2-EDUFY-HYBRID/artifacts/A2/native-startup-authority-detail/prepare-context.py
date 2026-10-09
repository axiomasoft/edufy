#!/usr/bin/env python3
"""Make only an owned ignored source-free build context; never Docker-build."""
import hashlib,json,shutil
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy');assert Path.cwd()==ROOT
OUT=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail'
SCRATCH=ROOT/'storage/hybrid/native-startup-authority-detail'
CONTEXT=SCRATCH/'build-context';(CONTEXT/'inputs/conf.d').mkdir(parents=True,exist_ok=True)
inputs=[(SCRATCH/'php-8.5.8-tar.source','php-8.5.8.tar.xz','58910198d19e873048fe87cdfe16bc790025417ede3d1651bfa1c4b533d573f2'),
        (SCRATCH/'redis-6.3.0-tar.source','redis-6.3.0.tgz','0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5'),
        (SCRATCH/'composer-2.10.2.source','composer.phar','5ee7125f8a30a34d246cefdc0bc85b8a783b28f2aec968994118512350d28027'),
        (OUT/'debian-inrelease.source','InRelease','98b25b5cd185c59d34aa6e4c3e9b5b8f01bbe9d104fe2dcfbcd30dc0a14a59ed')]
for src,name,digest in inputs:
 assert hashlib.sha256(src.read_bytes()).hexdigest()==digest
 shutil.copyfile(src,CONTEXT/'inputs'/name)
(CONTEXT/'inputs/sha256sums').write_text(''.join(f'{h}  {name}\n' for _,name,h in inputs))
native=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/primary-launch-implementation/native-audit/native-bytes.json'
assert hashlib.sha256(native.read_bytes()).hexdigest()=='57518af22fcd65cda9d679fb7e5a95d319a17c8c35d5b4af99864292e1c10109'
data=json.loads(native.read_text());audit=json.loads((ROOT/'architecture/authority/php-cli-startup-v1.json').read_text())
config=[]
for path,digest in audit['ini_files'].items():
 assert path.startswith('/usr/local/etc/php/conf.d/')
 raw=data['configuration'][path].encode(); assert hashlib.sha256(raw).hexdigest()==digest
 (CONTEXT/'inputs/conf.d'/Path(path).name).write_bytes(raw)
 config.append(dict(path=path,sha256=digest))
shutil.copyfile(OUT/'Dockerfile.proposed',CONTEXT/'Dockerfile')
(CONTEXT/'.dockerignore').write_text('*\n!Dockerfile\n!inputs/\n!inputs/**\n')
receipt=dict(context=str(CONTEXT.relative_to(ROOT)),inputs=[dict(file=name,sha256=h) for _,name,h in inputs],
             ini_files=config,source_free=True,product_build_performed=False,
             dockerfile_sha256=hashlib.sha256((CONTEXT/'Dockerfile').read_bytes()).hexdigest())
(OUT/'context-preparation.json').write_text(json.dumps(receipt,indent=2,sort_keys=True)+'\n')
print(json.dumps(receipt,indent=2,sort_keys=True))
