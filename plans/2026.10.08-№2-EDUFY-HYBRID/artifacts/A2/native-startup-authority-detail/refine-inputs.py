#!/usr/bin/env python3
"""Bound upstream materials and downloads; no Docker build or PHP execution."""
from concurrent.futures import ThreadPoolExecutor
import hashlib,json,subprocess,urllib.request
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy'); assert Path.cwd()==ROOT
OUT=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail'
SCRATCH=ROOT/'storage/hybrid/native-startup-authority-detail'; SCRATCH.mkdir(exist_ok=True)
def fetch(item):
 name,url,tracked=item
 try:
  with urllib.request.urlopen(urllib.request.Request(url,headers={'User-Agent':'edufy-la2-bounded-research'}),timeout=40) as r: body=r.read();status=r.status
  target=(OUT if tracked else SCRATCH)/(name+'.source');target.write_bytes(body)
  return dict(name=name,url=url,http_status=status,sha256=hashlib.sha256(body).hexdigest(),bytes=len(body),path=str(target.relative_to(ROOT)))
 except Exception as e: return dict(name=name,url=url,error=str(e))
sources=[('php-git-tag-object','https://api.github.com/repos/php/php-src/git/tags/8a3b5a5124006c11a8fbfce838ec7dd53615cc77',True),
 ('redis-git-tag-object','https://api.github.com/repos/phpredis/phpredis/git/tags/aa4302d0e86d2cae3713cd91ff232efdafd799e9',True),
 ('php-8.5.8-tar','https://www.php.net/distributions/php-8.5.8.tar.xz',False),
 ('redis-6.3.0-tar','https://pecl.php.net/get/redis-6.3.0.tgz',False),
 ('composer-2.10.2','https://getcomposer.org/download/2.10.2/composer.phar',False),
 ('serversideup-build-workflow','https://raw.githubusercontent.com/serversideup/docker-php/49039c24f2d59284e8a36a58966f86285d24f762/.github/workflows/service_build-images.yml',True),
 ('serversideup-publish-workflow','https://raw.githubusercontent.com/serversideup/docker-php/49039c24f2d59284e8a36a58966f86285d24f762/.github/workflows/service_publish-images.yml',True)]
with ThreadPoolExecutor(max_workers=5) as ex: downloaded=list(ex.map(fetch,sources))
(OUT/'immutable-downloads.json').write_text(json.dumps(downloaded,indent=2,sort_keys=True)+'\n')
base='php@sha256:1d0a201d68cd96cf7d328c987386728f0a179453e789280d4353fbe98d7b3efe'
def run(item):
 name,args=item;argv=['docker','buildx','imagetools','inspect',base]+args
 try:
  r=subprocess.run(argv,cwd=ROOT,capture_output=True,timeout=40);code,out,err=r.returncode,r.stdout,r.stderr
 except subprocess.TimeoutExpired as e:code,out,err=124,e.stdout or b'',e.stderr or b''
 (OUT/(name+'.stdout')).write_bytes(out);(OUT/(name+'.stderr')).write_bytes(err)
 return dict(name=name,argv=argv,exit=code,stdout_sha256=hashlib.sha256(out).hexdigest(),stderr_sha256=hashlib.sha256(err).hexdigest())
with ThreadPoolExecutor(max_workers=3) as ex: commands=list(ex.map(run,[('official-php-index',['--raw']),('official-php-provenance',['--format','{{json .Provenance}}']),('official-php-sbom',['--format','{{json .SBOM}}'])]))
(OUT/'official-php-commands.json').write_text(json.dumps(commands,indent=2,sort_keys=True)+'\n')
print(json.dumps(dict(downloads=downloaded,commands=commands),indent=2,sort_keys=True))
