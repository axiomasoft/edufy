#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
python3 - "$@" <<'PY'
import copy
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time
import uuid

sys.dont_write_bytecode = True
root = Path.cwd()

def validate(config):
    services = config['services']
    assert set(services) == {'app', 'queue', 'scheduler', 'pgsql', 'redis'}, 'Unexpected service/build helper'
    images = set()
    for name in ['app', 'queue', 'scheduler']:
        service = services[name]
        image = service['image']
        assert '@sha256:' in image or re.search(r':(?!latest$)[^/:]+$', image), 'Explicit non-latest image required'
        assert 'build' not in service and 'container_name' not in service, 'Build/fixed container name forbidden'
        assert service.get('user', 'www-data') not in ['root', '0', '0:0'], 'Root application forbidden'
        mounts = service.get('volumes', [])
        assert len(mounts) == 1, 'Only dedicated storage may be mounted'
        mount = mounts[0]
        assert mount['type'] == 'volume' and mount['source'] == 'app_storage' and mount['target'] == '/var/www/html/storage', 'Source/vendor/build mount forbidden'
        images.add(image)
    assert len(images) == 1, 'Application roles must share one image'

if len(sys.argv) == 3 and sys.argv[1] == '--validate-config':
    try:
        validate(json.loads(Path(sys.argv[2]).read_text()))
    except (AssertionError, KeyError) as error:
        sys.exit(str(error))
    sys.exit(0)
assert len(sys.argv) == 1, 'Usage: application-image-contract.sh [--validate-config file.json]'

spec = importlib.util.spec_from_file_location('image_builder', root / 'docker/build-application.py')
builder = importlib.util.module_from_spec(spec)
spec.loader.exec_module(builder)
image = os.environ.get('EDUFY_CONTRACT_IMAGE')
if not image:
    revision = builder.snapshot()
    image = 'edufy/app:' + revision
    builder.build(revision, image)
metadata = json.loads(subprocess.check_output(['docker', 'image', 'inspect', image]))[0]
image_id = metadata['Id']
revision = metadata['Config']['Labels']['org.opencontainers.image.revision']
assert re.fullmatch('[0-9a-f]{40}', revision), 'Missing immutable revision'
assert metadata['Config']['User'] == 'www-data'

run_id = 'edufy_image_' + uuid.uuid4().hex[:12]
# No host app environment, .env, credentials, external adapters or published DB ports.
env = {k: v for k, v in os.environ.items() if k in ['PATH', 'HOME', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_CONFIG', 'XDG_RUNTIME_DIR']}
env.update(EDUFY_IMAGE=image, APP_KEY='base64:' + 'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=',
           APP_URL='http://localhost', APP_PORT='0', DB_DATABASE=run_id + '_test',
           DB_USERNAME='image_contract', DB_PASSWORD='local_dummy_image_contract',
           QUEUE_CONNECTION='redis', CACHE_STORE='array', SESSION_DRIVER='array')

with tempfile.TemporaryDirectory(prefix='edufy-image-contract-') as tmp:
    empty_env = Path(tmp) / 'empty.env'
    empty_env.touch()
    compose = ['docker', 'compose', '--env-file', str(empty_env), '-p', run_id,
               '-f', str(root / 'compose.prod.yaml')]
    def run(*args, capture=False, check=True):
        result = subprocess.run([*compose, *args], env=env, text=True,
                                stdout=subprocess.PIPE if capture else None)
        if check and result.returncode:
            if capture:
                print(result.stdout, file=sys.stderr)
            result.check_returncode()
        return result
    run('config', '--quiet')
    config = json.loads(run('config', '--format', 'json', capture=True).stdout)
    validate(config)
    # Exercise the actual rejecting CLI, not a grep surrogate.
    for kind in ['source-mount', 'latest']:
        bad = copy.deepcopy(config)
        if kind == 'source-mount':
            bad['services']['queue']['volumes'].append(dict(type='bind', source=str(root), target='/var/www/html'))
        else:
            for name in ['app', 'queue', 'scheduler']:
                bad['services'][name]['image'] = 'edufy/app:latest'
        fixture = Path(tmp) / (kind + '.json')
        fixture.write_text(json.dumps(bad))
        result = subprocess.run(['bash', 'docker/tests/application-image-contract.sh', '--validate-config', str(fixture)], capture_output=True, text=True)
        assert result.returncode != 0, kind + ' fixture was accepted'
        print('PASS negative ' + kind + ': exit ' + str(result.returncode), flush=True)
    missing = subprocess.run(['python3', 'docker/build-application.py', '--revision', revision, '--prepare-only'],
                             env=dict(os.environ, CHATOM_PATH=tmp + '/missing-chatom'), capture_output=True, text=True)
    assert missing.returncode != 0 and 'missing-chatom' in missing.stderr, 'Unavailable private source was accepted'
    print('PASS negative unavailable private source: exit ' + str(missing.returncode), flush=True)
    # Restrict the real probe to an internal network too.
    override = Path(tmp) / 'isolated.json'
    override.write_text(json.dumps({'networks': {'edufy_network': {'internal': True}}}))
    compose += ['-f', str(override)]
    try:
        run('up', '-d', '--wait', '--wait-timeout', '150', 'app')
        def app(*args):
            return run('exec', '-T', 'app', *args, capture=True).stdout.strip()
        assert app('id', '-u') != '0'
        assert app('curl', '-fsS', '-o', '/dev/null', '-w', '%{http_code}', 'http://127.0.0.1:8080/up') == '200'
        app('sh', '-ec', 'test -f vendor/autoload.php; test -f vendor/composer/installed.json; test -f public/build/manifest.json; test ! -e .env; test ! -e .git; test ! -d node_modules; test ! -d /opt/chatom; test ! -d /opt/azguard')
        app('composer', 'check-platform-reqs', '--no-dev')
        app('php', '-r', '$m=json_decode(file_get_contents("public/build/manifest.json"),true,512,JSON_THROW_ON_ERROR); foreach($m as $a) { if(!is_file("public/build/".$a["file"])) exit(1); }')
        # Verify actual target before DDL. This database only exists in this new project.
        db = run('exec', '-T', 'pgsql', 'psql', '-U', env['DB_USERNAME'], '-d', env['DB_DATABASE'], '-Atc', 'select current_database()', capture=True).stdout.strip()
        assert db == run_id + '_test'
        app('php', '-r', r'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); if (Illuminate\Support\Facades\DB::selectOne("select current_database() as name")->name !== getenv("DB_DATABASE")) exit(1);')
        app('php', 'artisan', 'migrate', '--force', '--no-interaction')
        run('up', '-d', 'queue', 'scheduler')
        time.sleep(4)
        ids = {}
        for role in ['app', 'queue', 'scheduler']:
            cid = run('ps', '-q', role, capture=True).stdout.strip()
            assert cid, 'Missing role: ' + role
            container = json.loads(subprocess.check_output(['docker', 'inspect', cid]))[0]
            assert container['State']['Running'] and container['RestartCount'] == 0, role + ' restarted/exited'
            assert container['Image'] == image_id, role + ' image differs'
            assert container['Config']['Labels']['org.opencontainers.image.revision'] == revision
            mounts = container['Mounts']
            assert len(mounts) == 1 and mounts[0]['Type'] == 'volume' and mounts[0]['Destination'] == '/var/www/html/storage'
            assert mounts[0]['Name'] == run_id + '_app_storage'
            ids[role] = container['Image']
            top = run('top', role, capture=True).stdout
            if role != 'app':
                assert ('queue:work' if role == 'queue' else 'schedule:work') in top, role + ' command absent'
        # Host edit after build must not change bytes or served content in the image.
        host = root / 'public/robots.txt'
        original = host.read_bytes()
        changed = original + b'\n# immutable-image-probe\n'
        before = app('sha256sum', 'public/robots.txt')
        try:
            host.write_bytes(changed)
            assert app('sha256sum', 'public/robots.txt') == before
            assert 'immutable-image-probe' not in app('curl', '-fsS', 'http://127.0.0.1:8080/robots.txt')
        finally:
            if host.read_bytes() == changed:
                host.write_bytes(original)
            else:
                backup = Path(tempfile.gettempdir()) / (run_id + '-robots.txt')
                backup.write_bytes(original)
                raise RuntimeError('Host file changed concurrently; original retained at ' + str(backup))
        app('sh', '-ec', 'echo image-contract > storage/app/contract.txt')
        assert run('exec', '-T', 'queue', 'cat', 'storage/app/contract.txt', capture=True).stdout.strip() == 'image-contract'
        report = dict(result='GREEN', project=run_id, image=image, image_id=image_id, revision=revision,
                      dependency_provenance=metadata['Config']['Labels']['net.edufy.dependency-provenance'],
                      roles=ids, health='/up 200', artifacts='composer + vendor + compiled assets',
                      migrations='isolated database only', source_mutation='unchanged', negative_fixtures=['source-mount', 'latest', 'unavailable-private-source'])
        print(json.dumps(report, indent=2), flush=True)
    finally:
        # Only the generated project is removed, never the shared development stack.
        run('down', '--volumes', '--remove-orphans')
    assert not subprocess.check_output(['docker', 'ps', '-aq', '--filter', 'label=com.docker.compose.project=' + run_id]).strip()
    assert not subprocess.check_output(['docker', 'volume', 'ls', '-q', '--filter', 'label=com.docker.compose.project=' + run_id]).strip()
    print('PASS selective cleanup: ' + run_id, flush=True)
PY
