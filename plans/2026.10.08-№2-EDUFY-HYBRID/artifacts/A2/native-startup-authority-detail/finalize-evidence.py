#!/usr/bin/env python3
import ast,base64,hashlib,json,re,subprocess,tarfile
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy');assert Path.cwd()==ROOT
OUT=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail'
SCRATCH=ROOT/'storage/hybrid/native-startup-authority-detail'
def digest(p):return hashlib.sha256(p.read_bytes()).hexdigest()
att=json.loads((OUT/'official-php-provenance.stdout').read_text())['linux/amd64']['SLSA']
info=att['metadata']['https://mobyproject.org/buildkit@v1#metadata']['source']['infos']
embedded=base64.b64decode(next(x['data'] for x in info if x['filename']=='Dockerfile'))
assert embedded==(OUT/'official-php-dockerfile.source').read_bytes()
hook_scope=[]
selected=json.loads((OUT/'module-source-closure.json').read_text())['modules']
prefixes=['php-8.5.8/'+x['source_directory']+'/' for x in selected]
prefixes+=['php-8.5.8/main/','php-8.5.8/Zend/','php-8.5.8/TSRM/']
with tarfile.open(SCRATCH/'php-8.5.8-tar.source','r:xz') as tar:
 for m in tar.getmembers():
  if not m.isfile() or not m.name.endswith('.c') or not any(m.name.startswith(p) for p in prefixes):continue
  body=tar.extractfile(m).read()
  hooks=[x.decode() for x in re.findall(rb'(?:PHP|ZEND)_(?:MINIT|RINIT|GINIT)_FUNCTION\s*\([^)]*\)',body)]
  if hooks:hook_scope.append(dict(file=m.name[len('php-8.5.8/'):],sha256=hashlib.sha256(body).hexdigest(),hooks=hooks))
(OUT/'startup-hook-index.json').write_text(json.dumps(hook_scope,indent=2,sort_keys=True)+'\n')
for p in OUT.glob('*.py'):ast.parse(p.read_text(),filename=str(p))
checks=dict(official_attested_dockerfile_matches_download=True,official_dockerfile_sha256=hashlib.sha256(embedded).hexdigest(),
            pinned_source_research_matches_archives=all(x['match'] for x in json.loads((OUT/'module-source-closure.json').read_text())['research_binding'].values()),
            python_sources_parse=True,recipe_built=False,containers_created=0,product_php_executed=False,
            startup_hook_index_is_review_scope_only=True)
(OUT/'pre-review-checks.json').write_text(json.dumps(checks,indent=2,sort_keys=True)+'\n')
print(json.dumps(checks,indent=2,sort_keys=True))
