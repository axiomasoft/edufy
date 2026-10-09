#!/usr/bin/env python3
"""Exact native primary execution from private current-epoch build provenance."""
import argparse
import ast
from dataclasses import dataclass
import json
import os
from pathlib import Path
import re
import subprocess
import tarfile
import uuid
import artifacts as a

ROOT = a.ROOT
OWNED = ROOT / 'storage/hybrid/resume-launch-integration-20261009'
CATALOG_PATH = 'architecture/manifests/launches.json'
AUDIT_PATH = 'architecture/authority/php-cli-startup-native-v2.json'
SCHEMA_PATH = 'scripts/hybrid/launches.schema.json'
CATALOG_SHA256 = '4a7578f79946c567db71fd2ae263d2bd5632e64fae2b8cf84f61ac29acfcdca3'
AUDIT_SHA256 = 'c11a24c873cd54ef4f2f3d5119519a28a02bce614b9879fe791a35c8e65dd65c'
SCHEMA_SHA256 = '5f2cdeefeacc0f59db0199a61d4dfebed4a3f579c5d581c98028bebe876cd432'
# Filled only by the independent root review's exact source activation. No CLI,
# environment, caller receipt or candidate can supply this release pin.
REVIEWED_RELEASE = None
_SEAL = object()
_EPOCH = uuid.uuid4().hex
_SPECS = {}
_ACTUALS = {}
_CACHES = {}

@dataclass(frozen=True)
class _CacheBundle:
    subject: object
    runtime: str
    role: str
    root: Path
    data: bytes
    inventory: bytes
    controller_sha256: str
    seal: object
    epoch: str

@dataclass(frozen=True)
class _LaunchSpec:
    subject: object
    runtime: str
    role: str
    variant: str
    launch: bytes
    startup: bytes
    audit: bytes
    cache: _CacheBundle | None
    controller_sha256: str
    seal: object
    epoch: str

@dataclass(frozen=True)
class _ActualLaunch:
    spec: _LaunchSpec
    evidence: bytes
    seal: object
    epoch: str


def _current(value, registry, kind):
    a.require(type(value) is kind and registry.get(id(value)) is value
        and value.seal is _SEAL and value.epoch == _EPOCH, 'LA_FOREIGN_OR_STALE_OBJECT')


def _json(raw):
    def pairs(items):
        result = {}
        for key,value in items:
            a.require(key not in result, 'LA_DUPLICATE_JSON')
            result[key] = value
        return result
    return json.loads(raw, object_pairs_hook=pairs)


def _catalog(*, require_release=True):
    if require_release:
        source_tree = ast.parse(Path(__file__).read_bytes())
        assignments = [node for node in source_tree.body if isinstance(node,ast.Assign)
            and any(isinstance(target,ast.Name) and target.id=='REVIEWED_RELEASE' for target in node.targets)]
        a.require(len(assignments)==1,'LA_RELEASE_SOURCE')
        declared = ast.literal_eval(assignments[0].value)
        a.require(declared == REVIEWED_RELEASE,'LA_CALLER_RELEASE_FLAG')
        a.require(declared is not None,'LA_INDEPENDENT_LAUNCH_REVIEW_PENDING')
        a.require(type(declared) is dict and set(declared)=={'path','sha256'},'LA_RELEASE_SHAPE')
        review_raw = a.local(declared['path']).read_bytes()
        a.require(a.digest(review_raw)==declared['sha256'],'LA_REVIEW_RELEASE_PIN')
        review = _json(review_raw)
        assignments[0].value = ast.Constant(value=None)
        normalized = a.digest(ast.dump(source_tree,include_attributes=False).encode())
        a.require(review == {'status':'independently_accepted','implementation_ast_sha256':normalized,
            'catalog_sha256':CATALOG_SHA256,'startup_audit_sha256':AUDIT_SHA256,'schema_sha256':SCHEMA_SHA256,
            'scope':'native CLI selected-process bootstrap; fixed HTTP-kernel request for http; no FPM/server/business delivery authority'},
            'LA_REVIEWED_IMPLEMENTATION_SCOPE_DRIFT')
    documents = []
    for path,digest in [(CATALOG_PATH,CATALOG_SHA256),(AUDIT_PATH,AUDIT_SHA256),(SCHEMA_PATH,SCHEMA_SHA256)]:
        raw = a.local(path).read_bytes()
        a.require(a.digest(raw) == digest, 'LA_TRUSTED_POLICY_DRIFT: '+path)
        documents.append(_json(raw))
    catalog,audit,schema = documents
    import jsonschema
    jsonschema.Draft202012Validator(schema).validate(catalog)
    a.require(catalog['startup_profile']['audit'] == {'path':AUDIT_PATH,'sha256':AUDIT_SHA256}, 'LA_AUDIT_PIN')
    a.require(catalog['startup_profile']['image_digest'] == audit['image_digest']
        and catalog['startup_profile']['initial_state_sha256'] == a.digest(a.canonical(audit['initial_state'])), 'LA_NATIVE_STARTUP_BINDING')
    for pointer in [audit['native_record'],audit['native_review']]:
        a.require(a.digest(a.local(pointer['path']).read_bytes()) == pointer['sha256'], 'LA_NATIVE_PROVENANCE_DRIFT')
    a.require(audit['collector_sha256'] == a.digest(a.local('scripts/hybrid/source-load-state.php').read_bytes()), 'LA_COLLECTOR_DRIFT')
    return catalog,audit


def _stage_scope(root):
    root = a.local(root)
    a.require(root.is_dir() and root.is_relative_to(ROOT/'storage/hybrid') and root != ROOT/'storage/hybrid', 'LA_ARTIFACT_ONLY_INPUT')
    # Reject filename-only before any general inventory reader can open secrets.
    for base,dirs,files in os.walk(root,followlinks=False):
        a.require(not any(name.lower() == 'insiders' or name == '.env' or name.startswith('.env.') for name in [*dirs,*files]), 'LA_EXCLUDED_ARTIFACT_PATH')
        a.require(not any((Path(base)/name).is_symlink() for name in [*dirs,*files]), 'LA_ARTIFACT_SYMLINK')
    return root


def verified_subject(root):
    root = _stage_scope(root)
    receipt = a.read_json(root/'artifact.json')
    a.require(receipt['schema_version'] == 1 and receipt['source_gate_state'] == 'accepted', 'LA_ACCEPTED_SOURCE_REQUIRED')
    return a.verified_build_subject(root,php='target')


def _subject(subject):
    a.assert_current_build_subject(subject,php='target')
    _stage_scope(subject['root'])
    data = _json(subject['data'])
    receipt = a.read_json(subject['root']/'artifact.json')
    a.require(receipt['schema_version'] == 1 and receipt['source_gate_state'] == 'accepted'
        and data['artifact_sha256'] == a.digest((subject['root']/'artifact.json').read_bytes()), 'LA_ACCEPTED_SOURCE_REQUIRED')
    a.require(not any(p.startswith(('bootstrap/cache/','storage/runtimes/')) for p in _json(subject['inventory'])), 'LA_PRISTINE_ARTIFACT_CACHE')
    return data,receipt


def _selection(data,runtime,role,catalog):
    a.require(runtime == data['runtime'] and runtime in catalog['selected_processes']
        and role in data['allowed_processes'] and role in catalog['selected_processes'][runtime], 'LA_CONTEXT_MISSING')
    a.require(data['allowed_processes'] == catalog['selected_processes'][runtime], 'LA_COMMITTED_ALLOWED_PROCESS_DRIFT')
    identity = {'schema_version':1,'runtime':runtime,'process':role,'revision':data['revision'],
        'composition_sha256':data['process_composition_sha256'][role],'artifact_sha256':data['artifact_sha256']}
    target = '/app/storage/runtimes/'+runtime+'/'+role+'/'+data['revision']+'/'+identity['composition_sha256']
    environment = _catalog_environment(catalog,runtime,role)
    return identity,target,environment


def _catalog_environment(catalog,runtime,role):
    audit = _json(a.local(AUDIT_PATH).read_bytes())
    environment = dict(audit['environment'],APP_RUNTIME=runtime,APP_PROCESS=role)
    environment.update(catalog['fixed_environment'])
    environment.update(catalog['primaries'][role]['environment'])
    a.require(not {'PHPRC','PHP_INI_SCAN_DIR','LD_PRELOAD','LD_LIBRARY_PATH','APP_REVISION','COMPOSER_VENDOR_DIR',
        'APP_CONFIG_CACHE','APP_ROUTES_CACHE','APP_EVENTS_CACHE','APP_SERVICES_CACHE','APP_PACKAGES_CACHE'} & set(environment), 'LA_STARTUP_ENVIRONMENT')
    return environment


def _owned_new(path):
    path = a.local(path,exists=False)
    a.require(path.is_relative_to(OWNED) and path != OWNED and not path.exists(), 'LA_OUTPUT_SCOPE')
    path.mkdir(parents=True,mode=0o700)
    return path


def _validate_cache(root,identity,*,sealed=True):
    root = a.local(root)
    inventory = a.file_inventory(root)
    document = _json((root/'identity.json').read_bytes())
    a.require({key:document.get(key) for key in identity} == identity, 'LA_CACHE_IDENTITY')
    a.require(type(document.get('sealed')) is bool and document['sealed'] is sealed
        and isinstance(document.get('generation'),str) and re.fullmatch('[a-zA-Z0-9_-]{1,80}',document['generation']), 'LA_CACHE_SEAL')
    expected = {'config.php','routes-v7.php','events.php','services.php','packages.php'}
    files,absent = document['files'],document['absent']
    a.require(set(files).isdisjoint(absent) and set(files)|set(absent) == expected and len(absent) == len(set(absent)), 'LA_CACHE_COVERAGE')
    a.require(set(inventory) == {'identity.json','.lock',*files} and all(inventory.get(name) == digest for name,digest in files.items()), 'LA_CACHE_PAYLOAD')
    a.require(inventory['.lock'] == a.digest(b''), 'LA_CACHE_LOCK')
    return document,inventory


def _derive_launch(subject,runtime,role,variant,cache=None):
    catalog,audit = _catalog()
    data,receipt = _subject(subject)
    a.require(variant in catalog['variants'], 'LA_VARIANT')
    identity,target,environment = _selection(data,runtime,role,catalog)
    if variant == 'cold':
        a.require(cache is None, 'LA_COLD_CACHE_INPUT')
        cache_data = {'mode':'cold','identity':identity,'files':{}}
    else:
        _current(cache,_CACHES,_CacheBundle)
        a.require(cache.subject is subject and (cache.runtime,cache.role)==(runtime,role)
            and cache.controller_sha256 == a.digest(Path(__file__).read_bytes()), 'LA_CACHE_CONTEXT_REUSE')
        document,inventory = _validate_cache(cache.root,identity)
        a.require(a.canonical(inventory) == cache.inventory and a.canonical(document) == cache.data, 'LA_CACHE_CURRENT_DRIFT')
        cache_data = {'mode':'cached','identity':identity,'files':inventory,'generation':document['generation']}
    primary = catalog['primaries'][role]
    a.require(primary['path'] in receipt['files'], 'LA_PRIMARY_SOURCE_MISSING')
    launch = {'primary':{'path':primary['path'],'sha256':receipt['files'][primary['path']]},
        'argv':primary['argv'],'cwd':'/app','environment':environment,'filesystem':{
        'read_only':True,'source_free_base_digest':audit['image_digest'],'artifact_inventory_sha256':data['inventory_sha256'],
        'identity_storage_target':target},'cache':cache_data,'observation_scope':primary['observation']}
    value = _LaunchSpec(subject,runtime,role,variant,a.canonical(launch),a.canonical(catalog['startup_profile']),
        a.canonical(audit),cache,a.digest(Path(__file__).read_bytes()),_SEAL,_EPOCH)
    _SPECS[id(value)] = value
    return value


def _spec_sha256(spec):
    return a.digest(a.canonical({'launch':_json(spec.launch),'startup':_json(spec.startup),
        'audit_sha256':a.digest(spec.audit),'subject_sha256':a.digest(spec.subject['data']),
        'runtime':spec.runtime,'role':spec.role,'variant':spec.variant,'controller_sha256':spec.controller_sha256,
        'catalog_sha256':CATALOG_SHA256,'reviewed_release':REVIEWED_RELEASE}))


def _tool_environment():
    for directory in [OWNED/'home',OWNED/'tmp',OWNED/'docker-config']:
        a.local(directory,exists=False).mkdir(parents=True,exist_ok=True)
    path = OWNED/'docker-config/config.json'
    if not path.exists(): a.write_json(path,{'auths':{}})
    a.require(a.read_json(path) == {'auths':{}}, 'LA_ISOLATED_DOCKER_CONFIG')
    return {'PATH':'/usr/bin:/bin','HOME':str(OWNED/'home'),'TMPDIR':str(OWNED/'tmp'),
        'DOCKER_CONFIG':str(OWNED/'docker-config'),'DOCKER_HOST':'unix:///var/run/docker.sock','LC_ALL':'C'}


def _docker(output,label,args,*,check=True,timeout=120):
    directory = output/'commands'/label
    a.require(not directory.exists(), 'LA_COMMAND_EVIDENCE_EXISTS')
    directory.mkdir(parents=True)
    env = _tool_environment()
    result = subprocess.run(['docker',*args],env=env,capture_output=True,timeout=timeout)
    (directory/'stdout').write_bytes(result.stdout);(directory/'stderr').write_bytes(result.stderr)
    a.write_json(directory/'command.json',{'argv':['docker',*args],'environment':env,'exit':result.returncode,
        'stdout_sha256':a.digest(result.stdout),'stderr_sha256':a.digest(result.stderr)})
    if check:a.require(result.returncode == 0,'LA_DOCKER_COMMAND_FAILED: '+label)
    return result


def _mount(source,target,readonly):
    return {'Type':'bind','Source':str(source),'Destination':target,'Mode':'','RW':not readonly,'Propagation':'rprivate'}


def _create_argv(image,argv,environment,mounts):
    result = ['container','create','--pull','never','--name','edufy-a2-native-'+uuid.uuid4().hex,
        '--read-only','--network','none','--no-healthcheck','--cap-drop','ALL','--security-opt','no-new-privileges',
        '--user',f'{os.getuid()}:{os.getgid()}','--hostname','edufy-primary','--workdir','/app',
        '--entrypoint','/usr/local/bin/php','--pids-limit','64','--memory','536870912']
    for mount in mounts:
        value = 'type=bind,src='+mount['Source']+',dst='+mount['Destination']+(',readonly' if not mount['RW'] else '')
        result.extend(['--mount',value])
    for key,value in sorted(environment.items()):result.extend(['--env',key+'='+value])
    return [*result,image,*argv]


def _validate_config(config,image,argv,environment,mounts):
    a.require(config['Image']==image and config['Path']=='/usr/local/bin/php' and config['Args']==argv, 'LA_IMAGE_EXECUTABLE_ARGV_DRIFT')
    actual = config['Config'];host = config['HostConfig']
    a.require(actual['Entrypoint']==['/usr/local/bin/php'] and actual['Cmd']==argv and actual['WorkingDir']=='/app'
        and actual['User']==f'{os.getuid()}:{os.getgid()}' and actual['Hostname']=='edufy-primary','LA_CONFIG_DRIFT')
    a.require(len(actual['Env'])==len(environment) and dict(x.split('=',1) for x in actual['Env'])==environment,'LA_ENVIRONMENT_DRIFT')
    a.require(host['ReadonlyRootfs'] and host['NetworkMode']=='none' and not host.get('PortBindings')
        and not host['Privileged'] and not host['PublishAllPorts'] and not host.get('Binds') and not host.get('Tmpfs')
        and not host.get('Devices') and not host.get('VolumesFrom') and host['CapDrop']==['ALL']
        and host['SecurityOpt']==['no-new-privileges'] and host['PidsLimit']==64 and host['Memory']==536870912, 'LA_UNSAFE_CONTAINER')
    a.require(actual['Healthcheck']['Test']==['NONE'] and not actual['Tty'] and not actual['OpenStdin'],'LA_SECONDARY_STARTUP')
    a.require(sorted(config['Mounts'],key=lambda x:x['Destination'])==sorted(mounts,key=lambda x:x['Destination']),'LA_MOUNT_DRIFT')


def _native_before_start(container,audit,output):
    expected = audit['native_files'];observed = {};components = {};application = [];ini = set()
    process = subprocess.Popen(['docker','container','export',container],env=_tool_environment(),stdout=subprocess.PIPE,stderr=subprocess.PIPE)
    try:
        with tarfile.open(fileobj=process.stdout,mode='r|') as archive:
            for item in archive:
                path = '/'+item.name.removeprefix('./').rstrip('/')
                a.require(not path.startswith('/../') and '..' not in Path(path).parts,'LA_UNSAFE_NATIVE_EXPORT_PATH')
                a.require(path not in components,'LA_DUPLICATE_NATIVE_EXPORT_PATH')
                components[path] = 'directory' if item.isdir() else 'symlink' if item.issym() else 'regular_file' if item.isfile() else 'other'
                if path.startswith('/usr/local/etc/php/conf.d/') and not item.isdir():ini.add(path)
                if path.startswith(('/app/','/var/www/html/')) or '/Modules/' in path:
                    application.append({'path':path,'type':components[path]})
                if path in expected:
                    if item.isfile():observed[path]={'type':'regular_file','sha256':a.digest(archive.extractfile(item).read())}
                    elif item.issym():observed[path]={'type':'symlink','sha256':None,'target':item.linkname}
                    else:raise ValueError('LA_NATIVE_TYPE: '+path)
        a.require(process.wait(timeout=120)==0,'LA_NATIVE_EXPORT')
    finally:
        if process.poll() is None:process.kill();process.wait()
        process.stdout.close();process.stderr.close()
    a.require(observed==expected,'LA_NATIVE_BYTES_TYPES_DRIFT')
    a.require(ini==set(audit['ini_files']) and '/usr/local/etc/php/php.ini' not in components,'LA_NATIVE_INI_SELECTION')
    a.require(all(item['type']=='directory' and '/Modules/' not in item['path'] for item in application),'LA_FOREIGN_IMAGE_SOURCE')
    for path in expected:
        for parent in Path(path).parents:
            if str(parent)!='/':a.require(components.get(str(parent))=='directory','LA_NATIVE_PATH_COMPONENT')
    a.write_json(output/'native-before-start.json',{'container_id':container,'observed':observed,
        'ini_files':sorted(ini),'source_free_application_paths':application,'inspection':'unstarted exact container raw export; no PHP'})


def _run_native(output,audit,argv,environment,mounts,*,before_start=None):
    image = audit['image_digest']
    images = _json(_docker(output,'image',['image','inspect',image]).stdout)
    a.require(len(images)==1 and images[0]['Id']==image and not images[0]['Config'].get('Volumes'),'LA_IMAGE_BINDING')
    created = _docker(output,'create',_create_argv(image,argv,environment,mounts)).stdout.decode().strip()
    a.require(re.fullmatch('[0-9a-f]{64}',created),'LA_OWNED_CONTAINER')
    a.write_json(output/'owned-resource.json',{'container_id':created,'automatic_cleanup':False,
        'purpose':'bounded artifact-only native primary/cache build','cleanup':'root exact returned ID coordination'})
    config = _json(_docker(output,'before',['container','inspect',created]).stdout)[0]
    _validate_config(config,image,argv,environment,mounts)
    a.require(config['State']['Status']=='created' and not config['State']['Running'],'LA_NOT_FRESH')
    _native_before_start(created,audit,output)
    if before_start is not None:before_start()
    try:
        result = _docker(output,'start',['container','start','--attach',created],check=False)
    except subprocess.TimeoutExpired:
        _docker(output,'timeout-stop',['container','stop','--time','1',created],check=False)
        raise
    after = _json(_docker(output,'after',['container','inspect',created]).stdout)[0]
    _validate_config(after,image,argv,environment,mounts)
    a.require(after['State']['Status']=='exited' and not after['State']['Running'] and not after['State']['OOMKilled']
        and not after['State']['Error'] and after['State']['ExitCode']==result.returncode,'LA_LIFECYCLE')
    (output/'stdout').write_bytes(result.stdout);(output/'stderr').write_bytes(result.stderr)
    return created,config,after,result
def validate_state(stdout, collector_path):
    a.require(isinstance(stdout, bytes) and stdout.endswith(b'\n'), 'LA_STATE_BYTES')
    try:
        state = json.loads(stdout)
    except (UnicodeDecodeError, json.JSONDecodeError) as error:
        raise ValueError('LA_STATE_JSON') from error
    expected = {'schema_version', 'php_version', 'sapi', 'ini', 'included_files', 'user_functions',
                'user_classes', 'autoloaders', 'wrappers', 'extensions', 'composer_files_guard'}
    a.require(type(state) is dict and set(state) == expected, 'LA_STATE_FIELDS')
    a.require(type(state['schema_version']) is int and state['schema_version'] == 1
              and type(state['autoloaders']) is int and state['autoloaders'] == 0
              and type(state['php_version']) is str and state['sapi'] == 'cli', 'LA_STATE_TYPES')
    for key in ('included_files', 'user_functions', 'user_classes', 'wrappers', 'extensions'):
        a.require(type(state[key]) is list and all(type(item) is str for item in state[key])
                  and len(state[key]) == len(set(state[key])), 'LA_STATE_LIST')
    a.require(state['included_files'] == [collector_path] and state['user_functions'] == []
              and state['user_classes'] == [], 'LA_STATE_USER_CODE')
    a.require(type(state['ini']) is dict and state['ini'] == {
        'auto_prepend_file': '', 'auto_append_file': '', 'opcache.preload': '', 'opcache.enable_cli': '0',
        'opcache.file_cache': '', 'zend.multibyte': 'Off', 'zend.script_encoding': '', 'disable_functions': ''}, 'LA_STATE_INI')
    guard = state['composer_files_guard']
    a.require(type(guard) is dict and set(guard) == {'present', 'type'} and guard['present'] is False
              and guard['type'] is None, 'LA_STATE_COMPOSER_GUARD')
    # Require one complete response; a prefix/trailer/duplicate-key JSON is not evidence.
    encoded = json.dumps(state, ensure_ascii=False, separators=(',', ':')).encode() + b'\n'
    a.require(encoded == stdout, 'LA_STATE_COMPLETE_STDOUT')
    canonical_state = {key: value for key, value in state.items() if key != 'included_files'}
    for key in ('wrappers', 'extensions'):
        canonical_state[key] = sorted(canonical_state[key])
    return canonical_state


CACHE_RUNNER = b'''<?php
// Fixed build tool. Each operation gets a fresh native PHP process; no app is
// loaded by this supervising process and no startup state is reset.
$generation = $argv[1] ?? '';
if (!preg_match('/^[a-f0-9]{32}$/D', $generation)) { throw new RuntimeException('Invalid generation'); }
$results = [];
foreach (['packages', 'config', 'routes', 'events', 'seal'] as $operation) {
    $command = ['/usr/local/bin/php', '/edufy-build/composer-runtime-hook.php', '--artifact=/app', '--generation='.$generation, '--operation='.$operation];
    $process = proc_open($command, [1=>['pipe','w'], 2=>['pipe','w']], $pipes, '/app');
    if (!is_resource($process)) { throw new RuntimeException('Cache child did not start'); }
    $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) { fwrite(STDERR, $stderr.$stdout); exit($exit); }
    $results[] = ['operation'=>$operation, 'argv'=>$command, 'exit'=>$exit, 'stdout_sha256'=>hash('sha256',$stdout), 'stderr_sha256'=>hash('sha256',$stderr), 'result'=>json_decode($stdout,true,flags:JSON_THROW_ON_ERROR)];
}
echo json_encode(['operations'=>$results],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\\n";
'''


def _identity_mountpoint(subject,target):
    relative = target.removeprefix('/app/')
    a.require(relative.startswith('storage/runtimes/'),'LA_IDENTITY_STORAGE_TARGET')
    path = a.local(subject['root']/a.safe_relative(relative),exists=False)
    path.mkdir(parents=True,exist_ok=True)
    a.require(path.is_dir() and not any(path.iterdir()),'LA_PRISTINE_IDENTITY_MOUNTPOINT')
    return path


def compile_caches(subject,runtime,role,owned_output):
    catalog,audit = _catalog()
    data,receipt = _subject(subject)
    identity,target,environment = _selection(data,runtime,role,catalog)
    output = _owned_new(owned_output)
    storage = output/'identity-storage';storage.mkdir()
    generation = uuid.uuid4().hex
    tools = output/'tools';tools.mkdir()
    helper = a.committed(data['revision'],'scripts/hybrid/composer-runtime-hook.php')
    a.require(helper == a.local('scripts/hybrid/composer-runtime-hook.php').read_bytes(),'LA_COMMITTED_CACHE_BUILD_HOOK_DRIFT')
    hook = tools/'composer-runtime-hook.php';hook.write_bytes(helper)
    runner = tools/'cache-runner.php';runner.write_bytes(CACHE_RUNNER)
    _identity_mountpoint(subject,target)
    before = a.file_inventory(subject['root'])
    mounts = [_mount(subject['root'],'/app',True),_mount(storage,target,False),
        _mount(hook,'/edufy-build/composer-runtime-hook.php',True),_mount(runner,'/edufy-build/cache-runner.php',True)]
    def prestart():
        a.require(a.file_inventory(subject['root'])==before and hook.read_bytes()==helper and runner.read_bytes()==CACHE_RUNNER,
            'LA_CACHE_COMPILE_INPUT_DRIFT')
        a.require(not any(storage.iterdir()),'LA_CACHE_GENERATION_NOT_FRESH')
    container,config,after,result = _run_native(output,audit,['/edufy-build/cache-runner.php',generation],environment,mounts,before_start=prestart)
    a.require(result.returncode==0,'LA_ACTUAL_CACHE_COMPILE_FAILED')
    operations = _json(result.stdout)['operations']
    a.require([x['operation'] for x in operations]==['packages','config','routes','events','seal'] and all(x['exit']==0 for x in operations),'LA_CACHE_OPERATION_COVERAGE')
    staged = a.local(storage/('build-'+generation)/'bootstrap')
    document,inventory = _validate_cache(staged,identity)
    for operation in operations:
        observed = operation['result']
        a.require(observed['runtime']==runtime and observed['process']==role
            and observed['cache_root']==target+'/build-'+generation+'/bootstrap', 'LA_CACHE_ACTUAL_OPERATION_CONTEXT')
    a.require(a.file_inventory(subject['root'])==before and hook.read_bytes()==helper and runner.read_bytes()==CACHE_RUNNER,
        'LA_CACHE_SOURCE_AFTER_DRIFT')
    proof = {'schema_version':1,'runtime':runtime,'role':role,'generation':generation,'container_id':container,
        'image_digest':audit['image_digest'],'argv':['/edufy-build/cache-runner.php',generation],
        'environment_sha256':a.digest(a.canonical(environment)),'mounts':mounts,'subject_sha256':a.digest(subject['data']),
        'helper_sha256':a.digest(helper),'helper_revision':data['revision'],'runner_sha256':a.digest(CACHE_RUNNER),
        'operations':operations,'cache_identity':document,'cache_identity_generation':document['generation'],
        'files':inventory,'exit':result.returncode}
    a.write_json(output/'actual-cache-build.json',proof)
    bundle = _CacheBundle(subject,runtime,role,staged,a.canonical(document),a.canonical(inventory),
        a.digest(Path(__file__).read_bytes()),_SEAL,_EPOCH)
    _CACHES[id(bundle)] = bundle
    return bundle


def execute_primary(spec,owned_output):
    _current(spec,_SPECS,_LaunchSpec)
    a.require(spec.controller_sha256==a.digest(Path(__file__).read_bytes()),'LA_CONTROLLER_DRIFT')
    _catalog()
    data,receipt = _subject(spec.subject)
    current = _derive_launch(spec.subject,spec.runtime,spec.role,spec.variant,spec.cache)
    a.require(current.launch==spec.launch and current.startup==spec.startup and current.audit==spec.audit,'LA_CURRENT_SPEC_DRIFT')
    output = _owned_new(owned_output)
    launch,audit = _json(spec.launch),_json(spec.audit)
    storage = output/'identity-storage';storage.mkdir()
    target = launch['filesystem']['identity_storage_target']
    _identity_mountpoint(spec.subject,target)
    before = a.file_inventory(spec.subject['root'])
    mounts = [_mount(spec.subject['root'],'/app',True),_mount(storage,target,False)]
    if spec.variant=='cached':
        (storage/'bootstrap').mkdir()
        mounts.append(_mount(spec.cache.root,target+'/bootstrap',True))
    def prestart():
        a.require(a.file_inventory(spec.subject['root'])==before,'LA_PRESTART_SOURCE_DRIFT')
        a.require(a.file_inventory(storage)=={},'LA_PRESTART_STORAGE_NOT_EMPTY')
        if spec.cache is not None:
            identity = launch['cache']['identity']
            document,inventory = _validate_cache(spec.cache.root,identity)
            a.require(a.canonical(document)==spec.cache.data and a.canonical(inventory)==spec.cache.inventory,'LA_PRESTART_CACHE_DRIFT')
    container,config,after,result = _run_native(output,audit,launch['argv'],launch['environment'],mounts,before_start=prestart)
    a.require(a.file_inventory(spec.subject['root'])==before,'LA_SOURCE_AFTER_DRIFT')
    if spec.cache is not None:a.require(a.canonical(a.file_inventory(spec.cache.root))==spec.cache.inventory,'LA_CACHE_AFTER_DRIFT')
    evidence = {'schema_version':2,'verification_nonce':uuid.uuid4().hex,'launch_spec_sha256':_spec_sha256(spec),
        'subject_sha256':a.digest(spec.subject['data']),'runtime':spec.runtime,'role':spec.role,'variant':spec.variant,
        'source_revision':data['revision'],'source_manifest_sha256':data['source_manifest_sha256'],
        'process_composition_sha256':data['process_composition_sha256'][spec.role],
        'classmap_sha256':data['classmap_sha256'],'packages_sha256':data['packages_sha256'],'autoload_sha256':data['autoload_sha256'],
        'cache_sha256':a.digest(a.canonical(launch['cache'])),'primary':launch['primary'],'container_id':container,
        'image_digest':audit['image_digest'],'executable':audit['executable'],'executable_sha256':audit['executable_sha256'],'sapi':'cli',
        'argv':launch['argv'],'cwd':'/app','environment_sha256':a.digest(a.canonical(launch['environment'])),
        'ini_files_sha256':a.digest(a.canonical(audit['ini_files'])),'startup_profile_sha256':a.digest(spec.startup),
        'startup_audit_sha256':a.digest(spec.audit),'resolved_config_sha256':a.digest(a.canonical(config)),
        'source_before_sha256':a.digest(a.canonical(before)),'source_after_sha256':a.digest(a.canonical(a.file_inventory(spec.subject['root']))),
        'owned_storage_before':{},'owned_storage_after':a.file_inventory(storage),'mounts':mounts,
        'exit':result.returncode,'stdout_sha256':a.digest(result.stdout),'stderr_sha256':a.digest(result.stderr),
        'observation_scope':launch['observation_scope'],'reviewed_release':REVIEWED_RELEASE}
    a.write_json(output/'actual-launch.json',evidence)
    value = _ActualLaunch(spec,a.canonical(evidence),_SEAL,_EPOCH)
    _ACTUALS[id(value)] = value
    return value


def validate_current_launch(actual,subject,runtime,role,variant):
    _current(actual,_ACTUALS,_ActualLaunch)
    a.require(actual.spec.subject is subject and (runtime,role,variant)==(actual.spec.runtime,actual.spec.role,actual.spec.variant),'LA_CONTEXT_REUSE')
    a.require(actual.spec.controller_sha256==a.digest(Path(__file__).read_bytes()),'LA_CONTROLLER_DRIFT')
    current = _derive_launch(subject,runtime,role,variant,actual.spec.cache)
    a.require(current.launch==actual.spec.launch and current.startup==actual.spec.startup and current.audit==actual.spec.audit,'LA_STALE_LAUNCH')
    _subject(subject)  # Common implementation genuinely rederives provenance.
    evidence = _json(actual.evidence)
    a.require(evidence['exit']==0,'LA_PRIMARY_FAILED')
    return evidence


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command',choices=['status','run'])
    parser.add_argument('--artifact');parser.add_argument('--output')
    parser.add_argument('--runtime',required=False);parser.add_argument('--role',required=False)
    parser.add_argument('--variant',choices=['cold','cached'],default='cold')
    args = parser.parse_args()
    if args.command=='status':
        catalog,audit = _catalog(require_release=False)
        print(a.canonical({'reviewed_release':REVIEWED_RELEASE,'native_image':audit['image_digest'],
            'runtime_process_pairs':sum(len(x) for x in catalog['selected_processes'].values()),
            'variants':catalog['variants'],'launch_enabled':REVIEWED_RELEASE is not None}).decode())
        return
    _catalog()
    a.require(args.artifact and args.output and args.runtime and args.role,'Explicit artifact/output/runtime/role required')
    subject = verified_subject(args.artifact)
    cache = compile_caches(subject,args.runtime,args.role,str(args.output)+'-cache-build') if args.variant=='cached' else None
    spec = _derive_launch(subject,args.runtime,args.role,args.variant,cache)
    actual = execute_primary(spec,args.output)
    print(a.canonical(validate_current_launch(actual,subject,args.runtime,args.role,args.variant)).decode())


if __name__=='__main__':
    try:main()
    except (ValueError,KeyError,OSError,subprocess.SubprocessError) as error:
        print(str(error),file=__import__('sys').stderr)
        raise SystemExit(1)
