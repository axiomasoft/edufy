#!/usr/bin/env python3
import json, os, subprocess, sys
from pathlib import Path
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = ROOT / 'storage/hybrid/primary-launch-implementation/native-audit'
IMAGE = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
def docker(*args):
    return subprocess.run(['docker', *args], capture_output=True, check=True).stdout
image = json.loads((OUT / 'image-inspect.json').read_text())
environment = dict(x.split('=', 1) for x in image['Config']['Env'])
environment.update(APP_ENV='testing', APP_RUNTIME='learning', APP_PROCESS='console', HOSTNAME='edufy-primary', HOME='/')
for label, command in [('environment', ['-0']), ('version', ['--version']), ('ini', ['--ini']), ('info', ['-i']), ('state', ['/diagnostic/source-load-state.php'])]:
    argv = ['docker', 'create', '--pull', 'never', '--read-only', '--network', 'none', '--no-healthcheck',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--user', f'{os.getuid()}:{os.getgid()}',
            '--hostname', 'edufy-primary', '--workdir', '/app', '--entrypoint', '/usr/bin/env' if label == 'environment' else '/usr/local/bin/php']
    for key, value in sorted(environment.items()): argv += ['--env', key + '=' + value]
    if label == 'state':
        argv += ['--mount', 'type=bind,src=' + str(ROOT / 'scripts/hybrid/source-load-state.php') + ',dst=/diagnostic/source-load-state.php,readonly']
    argv += [IMAGE, *command]
    cid = subprocess.run(argv, capture_output=True, check=True).stdout.decode().strip()
    try:
        inspect = json.loads(docker('inspect', cid))[0]
        (OUT / (label + '-inspect.json')).write_text(json.dumps(inspect, sort_keys=True, indent=2) + '\n')
        result = subprocess.run(['docker', 'start', '--attach', cid], capture_output=True)
        logs = subprocess.run(['docker', 'logs', cid], capture_output=True, check=True)
        after = json.loads(docker('inspect', cid))[0]
        (OUT / (label + '.stdout')).write_bytes(logs.stdout)
        (OUT / (label + '.stderr')).write_bytes(logs.stderr)
        (OUT / (label + '-command.json')).write_text(json.dumps({'create_argv': argv, 'container_id': cid,
            'start_exit': result.returncode, 'exit': after['State']['ExitCode']}, sort_keys=True, indent=2) + '\n')
        assert after['State']['ExitCode'] == 0
    finally:
        cleanup = subprocess.run(['docker', 'rm', cid], capture_output=True)
        (OUT / (label + '-cleanup.json')).write_text(json.dumps({'argv': ['docker', 'rm', cid], 'exit': cleanup.returncode}) + '\n')
        assert cleanup.returncode == 0
print((OUT / 'state.stdout').read_text())
