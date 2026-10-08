#!/usr/bin/env python3
"""Read bytes from one exact owned unstarted native-image container."""
import hashlib
import json
import subprocess
import tarfile
from pathlib import Path

ROOT = Path('/home/vostrikov/projects/edufy')
OUT = ROOT / 'storage/hybrid/primary-launch-implementation/native-audit'
OUT.mkdir(parents=True, exist_ok=True)
IMAGE = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'

def write(name, value):
    (OUT / name).write_text(json.dumps(value, sort_keys=True, ensure_ascii=False, indent=2) + '\n')

def docker(*args):
    return subprocess.run(['docker', *args], capture_output=True, check=True).stdout

image = json.loads(docker('image', 'inspect', IMAGE))[0]
write('image-inspect.json', image)
argv = ['docker', 'create', '--read-only', '--network', 'none', '--no-healthcheck', '--entrypoint', '/usr/bin/true', IMAGE]
cid = subprocess.run(argv, capture_output=True, check=True).stdout.decode().strip()
write('export-control.json', {'container_id': cid, 'create_argv': argv})
files, paths, contents = {}, [], {}
try:
    write('export-container-inspect.json', json.loads(docker('inspect', cid))[0])
    process = subprocess.Popen(['docker', 'export', cid], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    archive = tarfile.open(fileobj=process.stdout, mode='r|')
    for item in archive:
        name = '/' + item.name.removeprefix('./')
        paths.append({'path': name, 'type': item.type.decode(), 'linkname': item.linkname})
        selected = (name == '/usr/local/bin/php' or name.startswith('/usr/local/etc/php/')
                    or (name.startswith('/usr/local/lib/php/extensions/') and name.endswith('.so'))
                    or name.endswith('/docker-php-serversideup-entrypoint'))
        if item.isfile() and selected:
            data = archive.extractfile(item).read()
            files[name] = hashlib.sha256(data).hexdigest()
            if name.startswith('/usr/local/etc/php/') or name.endswith('/docker-php-serversideup-entrypoint'):
                contents[name] = data.decode()
    assert process.wait() == 0, process.stderr.read().decode()
finally:
    cleanup = subprocess.run(['docker', 'rm', cid], capture_output=True)
    write('export-cleanup.json', {'argv': ['docker', 'rm', cid], 'exit': cleanup.returncode,
                                  'stdout': cleanup.stdout.decode(), 'stderr': cleanup.stderr.decode()})
    assert cleanup.returncode == 0
write('native-bytes.json', {'files': files, 'configuration': contents, 'image_digest': IMAGE})
write('filesystem-paths.json', paths)
write('source-free-check.json', {'application_paths': [x for x in paths if x['path'].startswith(('/app/', '/var/www/html/'))],
                               'module_paths': [x for x in paths if '/Modules/' in x['path']]})
print(json.dumps({'native_files': len(files), 'paths': len(paths), 'ini': contents}, indent=2))
