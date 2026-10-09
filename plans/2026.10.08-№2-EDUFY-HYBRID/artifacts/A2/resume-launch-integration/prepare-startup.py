#!/usr/bin/env python3
"""Actual source-free collector; no product-launch grant or automatic cleanup."""
import importlib.util,json,os,re,subprocess,sys,tarfile
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy');assert Path.cwd()==ROOT
sys.path.insert(0,str(ROOT/'scripts/hybrid'));import artifacts as a
ART=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-launch-integration'
OWNED=ROOT/'storage/hybrid/resume-launch-integration-20261009'
for path in [OWNED,OWNED/'docker-config',OWNED/'home',OWNED/'tmp']:path.mkdir(parents=True,exist_ok=True)
a.write_json(OWNED/'docker-config/config.json',{'auths':{}})
ENV={'PATH':'/usr/bin:/bin','HOME':str(OWNED/'home'),'TMPDIR':str(OWNED/'tmp'),'DOCKER_CONFIG':str(OWNED/'docker-config'),'DOCKER_HOST':'unix:///var/run/docker.sock','LC_ALL':'C'}
def pinned(path,digest):
 raw=(ROOT/path).read_bytes();a.require(a.digest(raw)==digest,'Exact collector input pin differs');return raw
record_path='plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-native-acceptance/native-first-final-3/native-build-record.json'
record_raw=pinned(record_path,'2f4836f2aca42014233f386b0065a7869105b332b56f95d2075fa6b36bcaaa0e');record=json.loads(record_raw)
review_path='plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-resume-native-review.md';review_raw=pinned(review_path,'506cb643f4490be73524f1706fd44a01bf34196ae03a8cbcea9e393298081a33')
collector=ROOT/'scripts/hybrid/source-load-state.php';collector_raw=pinned('scripts/hybrid/source-load-state.php','3a745742f2b3d5ed0f797448aa9df176ad73419878e7949f8cdf4d5897e296a5');target='/edufy-startup/source-load-state.php'
probe=a.read_json(ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-native-acceptance/native-resume-20261009-attempt3-probe/runtime-probes.json');environment=probe['observations'][0]['effective_environment'];image=record['image_id']
a.require(not {'PHPRC','PHP_INI_SCAN_DIR','LD_PRELOAD','LD_LIBRARY_PATH'}&set(environment),'Collector startup environment')
def run(label,args):
 directory=ART/'collector'/('attempt2-'+label);a.require(not directory.exists(),'Collector evidence exists');directory.mkdir(parents=True)
 result=subprocess.run(['docker',*args],env=ENV,capture_output=True,timeout=120)
 (directory/'stdout').write_bytes(result.stdout);(directory/'stderr').write_bytes(result.stderr)
 a.write_json(directory/'command.json',{'argv':['docker',*args],'environment':ENV,'exit':result.returncode,'stdout_sha256':a.digest(result.stdout),'stderr_sha256':a.digest(result.stderr)})
 a.require(result.returncode==0,'Collector command failed: '+label);return result
images=json.loads(run('image',['image','inspect',image]).stdout);a.require(len(images)==1 and images[0]['Id']==image and not images[0]['Config'].get('Volumes'),'Collector exact image/default volumes')
argv=['container','create','--pull','never','--name','edufy-a2-native-startup-resume-20261009','--read-only','--network','none','--no-healthcheck','--cap-drop','ALL','--security-opt','no-new-privileges','--user',str(os.getuid())+':'+str(os.getgid()),'--hostname','edufy-primary','--workdir','/app','--entrypoint','/usr/local/bin/php','--mount','type=bind,src='+str(collector)+',dst='+target+',readonly']
for key,value in sorted(environment.items()):argv+=['--env',key+'='+value]
argv += [image,target]
container=a.read_json(ART/'collector/owned-resource.json')['container_id'];a.require(re.fullmatch('[0-9a-f]{64}',container),'Collector exact returned container ID')
a.write_json(ART/'collector/owned-resource.json',{'container_id':container,'purpose':'fixed sourcefree initial-state diagnostic','automatic_cleanup':False,'cleanup':'root exact returned ID coordination'})
config=json.loads(run('before',['container','inspect',container]).stdout)[0];mount={'Type':'bind','Source':str(collector),'Destination':target,'Mode':'','RW':False,'Propagation':'rprivate'}
a.require(config['Image']==image and config['Path']=='/usr/local/bin/php' and config['Args']==[target] and config['Mounts']==[mount],'Collector literal image/argv/only fixed diagnostic mount')
h=config['HostConfig'];a.require(h['ReadonlyRootfs'] and h['NetworkMode']=='none' and not h['Binds'] and not h['PortBindings'] and not h['Privileged'] and h['CapDrop']==['ALL'] and h['SecurityOpt']==['no-new-privileges'] and not h.get('Tmpfs') and not h['Devices'] and not h['VolumesFrom'],'Collector actual isolation')
a.require(dict(v.split('=',1) for v in config['Config']['Env'])==environment,'Collector exact effective environment')
expected={f['path']:{k:v for k,v in f.items() if k in ['type','sha256','target']} for f in [*record['native_files'],*record['native_dependencies'],*record['configuration'],*record['evidence']['loader_configuration']]}
observed={};ini_set=set();application=[]
proc=subprocess.Popen(['docker','container','export',container],env=ENV,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
with tarfile.open(fileobj=proc.stdout,mode='r|') as archive:
 for item in archive:
  path='/'+item.name.removeprefix('./')
  if path.startswith('/usr/local/etc/php/conf.d/') and not item.isdir():ini_set.add(path)
  if path.startswith(('/app/','/var/www/html/')) or '/Modules/' in path:application.append({'path':path,'directory':item.isdir()})
  if path in expected:
   if item.isfile():observed[path]={'type':'regular_file','sha256':a.digest(archive.extractfile(item).read())}
   elif item.issym():observed[path]={'type':'symlink','sha256':None,'target':item.linkname}
   else:raise ValueError('Collector unexpected native file type')
a.require(proc.wait(timeout=120)==0 and observed==expected,'Collector actual native/export byte/type binding')
a.require(ini_set=={f['path'] for f in record['configuration']} and all(x['directory'] for x in application),'Collector exact INIs/sourcefree image')
a.write_json(ART/'collector/native-before-start.json',{'container_id':container,'observed':observed,'ini_set':sorted(ini_set),'application_paths':application})
stdout=run('start',['container','start','--attach',container]).stdout
spec=importlib.util.spec_from_file_location('old_launch',ROOT/'scripts/hybrid/primary-launch.py');old=importlib.util.module_from_spec(spec);sys.modules[spec.name]=old;spec.loader.exec_module(old)
state=old.validate_state(stdout,target)
after=json.loads(run('after',['container','inspect',container]).stdout)[0];a.require(after['State']['ExitCode']==0 and not after['State']['Running'] and after['Image']==image,'Collector actual terminal state')
a.require(collector.read_bytes()==collector_raw,'Collector before/after drift')
audit={'schema_version':2,'status':'launch_review_pending','image_digest':image,'php_version':state['php_version'],'sapi':'cli','executable':'/usr/local/bin/php','executable_sha256':next(f['sha256'] for f in record['native_files'] if f['path']=='/usr/local/bin/php'),'environment':environment,'ini_files':{f['path']:f['sha256'] for f in record['configuration']},'ini_selection':{'loaded_file':None,'compiled_path':'/usr/local/etc/php','compiled_scan_dirs':'/usr/local/etc/php/conf.d','scanned_files':[f['path'] for f in record['configuration']]},'extensions':{name:{'binary_path':next((f['path'] for f in record['native_files'] if f['path'].endswith('/'+name+'.so')),None),'binary_sha256':next((f['sha256'] for f in record['native_files'] if f['path'].endswith('/'+name+'.so')),None)} for name in state['extensions']},'native_files':expected,'initial_state':state,'initial_state_sha256':a.digest(a.canonical(state)),'collector_path':target,'collector_sha256':a.digest(collector_raw),'collector_stdout_sha256':a.digest(stdout),'collector_observation':{'path':str((ART/'collector').relative_to(ROOT)),'container_id':container,'exit':0,'literal_mount':mount,'command_prefix':'attempt2-'},'native_record':{'path':record_path,'sha256':a.digest(record_raw)},'native_review':{'path':review_path,'sha256':a.digest(review_raw)},'native_trust_premise':'Exact reviewed official PHP distribution, bundled extensions, Redis release and linked signed/inherited distro closure implement documented startup/module registration; no arbitrary native-C correctness claim.','constraints':{'sapi':'cli','no_secondary_startup':True,'no_primary_ini':True,'role_environment_delta':['APP_RUNTIME','APP_PROCESS'],'http_fpm_startup_admitted':False}}
a.write_json(ROOT/'architecture/authority/php-cli-startup-native-v2.json',audit)
a.write_json(ART/'collector/result.json',{'status':'actual_sourcefree_initial_state_observed','audit_sha256':a.digest((ROOT/'architecture/authority/php-cli-startup-native-v2.json').read_bytes()),'initial_state_sha256':audit['initial_state_sha256'],'image_id':image,'launch_authority_granted':False})
print('actual sourcefree initial state: exit0; separate launch review remains pending')
