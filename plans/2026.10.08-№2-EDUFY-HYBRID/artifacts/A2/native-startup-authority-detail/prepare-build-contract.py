#!/usr/bin/env python3
"""Prepare pinned recipe inputs and extension review scope, never build/run PHP."""
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
import hashlib,json,tarfile,urllib.request
ROOT=Path('/home/vostrikov/projects/edufy'); assert Path.cwd()==ROOT
OUT=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail'
SCRATCH=ROOT/'storage/hybrid/native-startup-authority-detail'
sources={
 'debian-inrelease':'https://snapshot.debian.org/archive/debian/20260716T000000Z/dists/trixie/InRelease',
 'official-php-dockerfile':'https://raw.githubusercontent.com/docker-library/php/a819a7d09d5597ce6ebfa58b32003e5e052bac37/8.5/trixie/fpm/Dockerfile',
}
def fetch(item):
 name,url=item
 try:
  with urllib.request.urlopen(urllib.request.Request(url,headers={'User-Agent':'edufy-la2-bounded-research'}),timeout=30) as r: body=r.read();resolved=r.url;status=r.status
  (OUT/(name+'.source')).write_bytes(body)
  return dict(name=name,url=url,resolved_url=resolved,http_status=status,sha256=hashlib.sha256(body).hexdigest(),bytes=len(body))
 except Exception as e: return dict(name=name,url=url,error=str(e))
with ThreadPoolExecutor(max_workers=2) as ex: fetched=list(ex.map(fetch,sources.items()))
(OUT/'recipe-source-downloads.json').write_text(json.dumps(fetched,indent=2,sort_keys=True)+'\n')
aud=json.loads((ROOT/'architecture/authority/php-cli-startup-v1.json').read_text())
modules=[]
with tarfile.open(SCRATCH/'php-8.5.8-tar.source','r:xz') as tar:
 for mod in aud['extensions']:
  if mod in ['Core','redis']: continue
  directory={'Zend OPcache':'opcache','PDO':'pdo','Phar':'phar','Reflection':'reflection','SPL':'spl','SimpleXML':'simplexml','lexbor':'dom/lexbor'}.get(mod,mod)
  members=[m for m in tar.getmembers() if m.isfile() and m.name.startswith('php-8.5.8/ext/'+directory+'/')]
  data={m.name[len('php-8.5.8/'):]:hashlib.sha256(tar.extractfile(m).read()).hexdigest() for m in members}
  modules.append(dict(module=mod,source_directory='ext/'+directory,source_files_sha256=data,shared=aud['extensions'][mod]['binary_path'] is not None))
 # Byte-bind research source files to the verified official tar rather than mutable tags.
 research_binding={}
 for name,path in [('php-cli','sapi/cli/php_cli.c'),('php-main','main/main.c'),('php-ini','main/php_ini.c'),('zend-startup','Zend/zend.c')]:
  content=tar.extractfile('php-8.5.8/'+path).read()
  research_binding[path]=dict(tar_sha256=hashlib.sha256(content).hexdigest(),download_sha256=hashlib.sha256((OUT/(name+'.source')).read_bytes()).hexdigest(),match=content==(OUT/(name+'.source')).read_bytes())
with tarfile.open(SCRATCH/'redis-6.3.0-tar.source','r:gz') as tar:
 member=next(m for m in tar.getmembers() if m.isfile() and m.name.endswith('/redis.c'))
 content=tar.extractfile(member).read()
 research_binding['redis.c']=dict(tar_sha256=hashlib.sha256(content).hexdigest(),download_sha256=hashlib.sha256((OUT/'phpredis.source').read_bytes()).hexdigest(),match=content==(OUT/'phpredis.source').read_bytes())
(OUT/'module-source-closure.json').write_text(json.dumps(dict(modules=modules,research_binding=research_binding),indent=2,sort_keys=True)+'\n')
print(json.dumps(dict(downloads=fetched,module_count=len(modules)+2,research_binding=research_binding),indent=2,sort_keys=True))
