#!/usr/bin/env python3
"""Read public primary sources; no local product execution or credentials."""
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
from pathlib import Path
import subprocess
import urllib.request

ROOT=Path('/home/vostrikov/projects/edufy')
OUT=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail'
assert Path.cwd()==ROOT
sources={
 'php-releases':'https://www.php.net/releases/index.php?json&version=8.5.8',
 'php-cli':'https://raw.githubusercontent.com/php/php-src/php-8.5.8/sapi/cli/php_cli.c',
 'php-main':'https://raw.githubusercontent.com/php/php-src/php-8.5.8/main/main.c',
 'php-ini':'https://raw.githubusercontent.com/php/php-src/php-8.5.8/main/php_ini.c',
 'zend-startup':'https://raw.githubusercontent.com/php/php-src/php-8.5.8/Zend/zend.c',
 'phpredis':'https://raw.githubusercontent.com/phpredis/phpredis/6.3.0/redis.c',
 'upstream-build-run':'https://api.github.com/repos/serversideup/docker-php/actions/runs/29319337385',
 'official-php-git-tag':'https://api.github.com/repos/php/php-src/git/ref/tags/php-8.5.8',
 'phpredis-git-tag':'https://api.github.com/repos/phpredis/phpredis/git/ref/tags/6.3.0',
 'composer-checksum':'https://getcomposer.org/download/2.10.2/composer.phar.sha256sum',
}
def fetch(pair):
 name,url=pair
 try:
  req=urllib.request.Request(url,headers={'User-Agent':'edufy-la2-bounded-research'})
  with urllib.request.urlopen(req,timeout=25) as r: body=r.read(); status=r.status
  (OUT/(name+'.source')).write_bytes(body)
  return dict(name=name,url=url,http_status=status,sha256=hashlib.sha256(body).hexdigest(),bytes=len(body))
 except Exception as e:
  return dict(name=name,url=url,error=str(e))
with ThreadPoolExecutor(max_workers=5) as ex: results=list(ex.map(fetch,sources.items()))
(OUT/'primary-sources.json').write_text(json.dumps(results,indent=2,sort_keys=True)+'\n')
commands=[('parent-index',['docker','buildx','imagetools','inspect','serversideup/php@sha256:185968e90401e65990a6f822225c46f1c79658e43bdf602f9cd13188f7af6295','--raw']),
 ('parent-provenance',['docker','buildx','imagetools','inspect','serversideup/php@sha256:185968e90401e65990a6f822225c46f1c79658e43bdf602f9cd13188f7af6295','--format','{{json .Provenance}}']),
 ('parent-sbom',['docker','buildx','imagetools','inspect','serversideup/php@sha256:185968e90401e65990a6f822225c46f1c79658e43bdf602f9cd13188f7af6295','--format','{{json .SBOM}}'])]
def run(pair):
 name,argv=pair
 try:
  r=subprocess.run(argv,cwd=ROOT,capture_output=True,timeout=40)
  code,out,err=r.returncode,r.stdout,r.stderr
 except subprocess.TimeoutExpired as e: code,out,err=124,e.stdout or b'',e.stderr or b''
 (OUT/(name+'.stdout')).write_bytes(out);(OUT/(name+'.stderr')).write_bytes(err)
 return dict(name=name,argv=argv,exit=code,stdout_sha256=hashlib.sha256(out).hexdigest(),stderr_sha256=hashlib.sha256(err).hexdigest())
with ThreadPoolExecutor(max_workers=3) as ex: commands=list(ex.map(run,commands))
(OUT/'remote-commands.json').write_text(json.dumps(commands,indent=2,sort_keys=True)+'\n')
print(json.dumps(dict(sources=results,commands=commands),indent=2,sort_keys=True))
