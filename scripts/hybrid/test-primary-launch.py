#!/usr/bin/env python3
"""Scoped controller negatives. No real owner boot, Docker/DB or environment file input."""
import copy,importlib.util,io,json,os,sys,tarfile,unittest,uuid
from pathlib import Path
from unittest import mock
sys.path.insert(0,str(Path(__file__).resolve().parent))
spec=importlib.util.spec_from_file_location('launch',Path(__file__).with_name('primary-launch.py'))
p=importlib.util.module_from_spec(spec);sys.modules[spec.name]=p;spec.loader.exec_module(p)
a=p.a

class LaunchControls(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.catalog,cls.audit=p._catalog(require_release=False)
        cls.root=p.OWNED/('controls-'+uuid.uuid4().hex);cls.root.mkdir(parents=True)

    def test_exact_real_catalog_and_native_initial_state(self):
        self.assertEqual(56,sum(map(len,self.catalog['selected_processes'].values())))
        self.assertEqual(['cold','cached'],self.catalog['variants'])
        self.assertEqual('sha256:e1dc131aa6045277f9f8d3a9995e9c7fba5cb0757e84c9ecbcbe90a2013e9702',self.audit['image_digest'])
        self.assertEqual(0,self.audit['initial_state']['autoloaders'])
        self.assertEqual([],self.audit['initial_state']['user_functions'])
        self.assertEqual(16,len(self.audit['ini_files']))

    def test_review_hold_precedes_provenance_or_docker(self):
        with mock.patch.object(a,'verified_build_subject') as common,mock.patch.object(p,'_docker') as docker:
            with self.assertRaisesRegex(ValueError,'REVIEW_PENDING'):p._derive_launch({},'learning','console','cold')
            common.assert_not_called();docker.assert_not_called()

    def test_ambient_release_field_cannot_activate_current_source(self):
        with mock.patch.object(p,'REVIEWED_RELEASE',{'path':'forged.json','sha256':'0'*64}),mock.patch.object(p,'_docker') as docker:
            with self.assertRaisesRegex(ValueError,'CALLER_RELEASE_FLAG'):p._catalog()
            docker.assert_not_called()

    def test_all_fiftysix_role_selections_are_explicit(self):
        for runtime,roles in self.catalog['selected_processes'].items():
            data={'runtime':runtime,'allowed_processes':roles,'revision':'a'*40,'artifact_sha256':'b'*64,'process_composition_sha256':{r:'c'*64 for r in roles}}
            for role in roles:
                identity,target,environment=p._selection(data,runtime,role,self.catalog)
                self.assertEqual((runtime,role),(environment['APP_RUNTIME'],environment['APP_PROCESS']))
                self.assertEqual('1',environment['EDUFY_A2_TRACE'])
                self.assertIn('/'+runtime+'/'+role+'/',target)
                self.assertEqual('b'*64,identity['artifact_sha256'])
                primary=self.catalog['primaries'][role]
                if role=='http':
                    self.assertEqual(['public/index.php',['/app/public/index.php']], [primary['path'],primary['argv']])
                    self.assertEqual('GET',environment['REQUEST_METHOD']);self.assertEqual('/up',environment['REQUEST_URI'])
                else:
                    self.assertEqual(['artisan',['/app/artisan','runtime:composition-check']],[primary['path'],primary['argv']])
                    self.assertNotIn('REQUEST_METHOD',environment)

    def test_wrong_role_runtime_and_committed_role_set_reject(self):
        data={'runtime':'learning','allowed_processes':['http','console'],'revision':'a'*40,'artifact_sha256':'b'*64,'process_composition_sha256':{'http':'c'*64,'console':'d'*64}}
        for runtime,role in [('admin','console'),('learning','worker')]:
            with self.assertRaises(ValueError):p._selection(data,runtime,role,self.catalog)
        changed=dict(data,allowed_processes=['console'])
        with self.assertRaises(ValueError):p._selection(changed,'learning','console',self.catalog)

    def test_forged_common_subject_never_replays_or_creates(self):
        with mock.patch.object(p,'_catalog',return_value=(self.catalog,self.audit)),mock.patch.object(a,'target_php') as tooling,mock.patch.object(p,'_docker') as docker:
            with self.assertRaisesRegex(ValueError,'Foreign or stale'):p._derive_launch({'root':self.root,'data':b'{}'},'learning','console','cold')
            tooling.assert_not_called();docker.assert_not_called()

    def test_serialized_or_stale_actual_and_cache_are_not_authority(self):
        for value,registry,kind in [({},p._ACTUALS,p._ActualLaunch),({},p._CACHES,p._CacheBundle)]:
            with self.assertRaises(ValueError):p._current(value,registry,kind)
        value=p._ActualLaunch(None,b'{}',p._SEAL,'old-epoch');p._ACTUALS[id(value)]=value
        with self.assertRaises(ValueError):p._current(value,p._ACTUALS,p._ActualLaunch)

    def test_literal_primary_mounts_exclude_repo_and_database(self):
        artifact=self.root/'artifact';artifact.mkdir()
        storage=self.root/'storage';storage.mkdir()
        mounts=[p._mount(artifact,'/app',True),p._mount(storage,'/app/storage/runtimes/learning/console/'+'a'*40+'/'+'b'*64,False)]
        argv=p._create_argv(self.audit['image_digest'],['/app/artisan','runtime:composition-check'],self.audit['environment'],mounts)
        literal=[argv[n+1] for n,v in enumerate(argv) if v=='--mount']
        self.assertEqual(2,len(literal));self.assertTrue(literal[0].endswith(',readonly'))
        self.assertNotIn(str(a.ROOT),[m['Source'] for m in mounts]);self.assertNotIn('--env-file',argv)
        self.assertIn('--read-only',argv);self.assertEqual('none',argv[argv.index('--network')+1])
        self.assertEqual(self.audit['image_digest'],argv[-3])

    def config_fixture(self):
        collector=a.read_json(a.ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-launch-integration/collector/attempt2-before/stdout')
        config=copy.deepcopy(collector[0])
        argv=['/app/artisan','runtime:composition-check'];env=p._catalog_environment(self.catalog,'learning','console')
        mounts=[p._mount(self.root,'/app',True)]
        config['Path']='/usr/local/bin/php';config['Args']=argv
        config['Config'].update(Entrypoint=['/usr/local/bin/php'],Cmd=argv,Env=[k+'='+v for k,v in env.items()])
        config['HostConfig'].update(PidsLimit=64,Memory=536870912);config['Mounts']=mounts
        return config,argv,env,mounts

    def test_inspected_literal_container_negative_controls(self):
        config,argv,env,mounts=self.config_fixture()
        p._validate_config(config,self.audit['image_digest'],argv,env,mounts)
        changes=[lambda c:c['Mounts'][0].update(RW=True),lambda c:c['Mounts'].append(p._mount(a.ROOT,'/owner',True)),
            lambda c:c['HostConfig'].update(NetworkMode='bridge'),lambda c:c['HostConfig'].update(ReadonlyRootfs=False),
            lambda c:c.update(Image='sha256:'+'0'*64),lambda c:c['Config']['Env'].append('LD_PRELOAD=/inert'),
            lambda c:c['Args'].__setitem__(0,'/owner/artisan'),lambda c:c['HostConfig'].update(PortBindings={'80/tcp':[{'HostPort':'80'}]})]
        for change in changes:
            modified=copy.deepcopy(config);change(modified)
            with self.assertRaises(ValueError):p._validate_config(modified,self.audit['image_digest'],argv,env,mounts)

    def test_startup_sensitive_env_override_rejected(self):
        modified=copy.deepcopy(self.catalog);modified['fixed_environment']['LD_PRELOAD']='/inert'
        with self.assertRaises(ValueError):p._catalog_environment(modified,'learning','console')

    def test_native_export_bytes_ini_types_and_components(self):
        # Inert synthetic tar transport; no fixture PHP is executed or mounted.
        payload=b'inert native-byte fixture';ini=b'extension=inert.so\n'
        audit={'native_files':{'/usr/local/bin/php':{'type':'regular_file','sha256':a.digest(payload)},
            '/usr/local/etc/php/conf.d/one.ini':{'type':'regular_file','sha256':a.digest(ini)},
            '/lib':{'type':'symlink','sha256':None,'target':'usr/lib'}},
            'ini_files':['/usr/local/etc/php/conf.d/one.ini']}
        def transport(change):
            stream=io.BytesIO()
            with tarfile.open(fileobj=stream,mode='w') as archive:
                entries=[(name,None) for name in ['usr','usr/local','usr/local/bin','usr/local/etc','usr/local/etc/php','usr/local/etc/php/conf.d','app']]
                entries += [('usr/local/bin/php',payload),('usr/local/etc/php/conf.d/one.ini',ini),('lib','usr/lib')]
                if change=='bytes':entries[-3]=('usr/local/bin/php',b'changed')
                if change=='ini':entries.append(('usr/local/etc/php/conf.d/extra.ini',b'extra'))
                if change=='application':entries.append(('app/inert',b'foreign source'))
                if change=='component':entries[2]=('usr/local/bin','elsewhere')
                if change=='duplicate':entries.append(('usr',None))
                if change=='link':entries[-1]=('lib','different')
                for name,value in entries:
                    item=tarfile.TarInfo(name)
                    if value is None:item.type=tarfile.DIRTYPE;archive.addfile(item)
                    elif isinstance(value,str):item.type=tarfile.SYMTYPE;item.linkname=value;archive.addfile(item)
                    else:item.size=len(value);archive.addfile(item,io.BytesIO(value))
            stream.seek(0)
            process=mock.Mock(stdout=stream,stderr=io.BytesIO(),wait=mock.Mock(return_value=0),poll=mock.Mock(return_value=0))
            return process
        output=self.root/'native-export';output.mkdir()
        with mock.patch.object(p.subprocess,'Popen',return_value=transport(None)):
            p._native_before_start('synthetic-never-executed',audit,output)
        for change in ['bytes','ini','application','component','duplicate','link']:
            with mock.patch.object(p.subprocess,'Popen',return_value=transport(change)):
                with self.assertRaises(ValueError):p._native_before_start('synthetic-never-executed',audit,output)

    def test_filename_only_excluded_stage_checks_do_not_open_inputs(self):
        root=self.root/'excluded';root.mkdir()
        with mock.patch.object(a,'verified_build_subject') as common, mock.patch.object(p.os,'walk',return_value=[(str(root),[],['.env'])]):
            with self.assertRaisesRegex(ValueError,'EXCLUDED'):p.verified_subject(root)
            common.assert_not_called()

    def test_cache_identity_payload_and_seal_are_exact(self):
        root=self.root/'cache';root.mkdir()
        identity={'schema_version':1,'runtime':'learning','process':'console','revision':'a'*40,'composition_sha256':'b'*64,'artifact_sha256':'c'*64}
        files={}
        for name in ['config.php','events.php','services.php','packages.php']:
            (root/name).write_bytes(b'<?php /* inert metadata-only fixture */ return [];');files[name]=a.digest((root/name).read_bytes())
        (root/'.lock').write_bytes(b'')
        document=dict(identity,generation='d'*24,sealed=True,files=files,absent=['routes-v7.php']);a.write_json(root/'identity.json',document)
        p._validate_cache(root,identity)
        (root/'config.php').write_bytes(b'changed fixture')
        with self.assertRaises(ValueError):p._validate_cache(root,identity)
        (root/'config.php').write_bytes(b'<?php /* inert metadata-only fixture */ return [];')
        modified=dict(document,process='http');a.write_json(root/'identity.json',modified)
        with self.assertRaises(ValueError):p._validate_cache(root,identity)
        modified=dict(document,sealed=False);a.write_json(root/'identity.json',modified)
        with self.assertRaises(ValueError):p._validate_cache(root,identity)

    def test_cache_build_runner_has_five_fresh_native_children(self):
        runner=p.CACHE_RUNNER.decode()
        self.assertIn("['packages', 'config', 'routes', 'events', 'seal']",runner)
        self.assertIn("'/usr/local/bin/php', '/edufy-build/composer-runtime-hook.php'",runner)
        self.assertIn('proc_open($command',runner);self.assertNotIn('vendor/autoload',runner)
        self.assertNotIn('eval(',runner);self.assertNotIn('auto_prepend',runner)

if __name__=='__main__':unittest.main(verbosity=2)
