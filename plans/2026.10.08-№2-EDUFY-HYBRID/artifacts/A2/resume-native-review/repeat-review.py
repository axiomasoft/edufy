#!/usr/bin/env python3
import hashlib
import importlib.util
import json
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).parent
spec=importlib.util.spec_from_file_location('native',ROOT/'scripts/hybrid/build-native-authority.py')
b=importlib.util.module_from_spec(spec);spec.loader.exec_module(b)
author=b.ART;run=b.PLAN/'artifacts/A2/resume-native';label=b.REPEAT_LABEL
first=b.parse_json(b.read(author/'native-first-final-3/native-build-record.json'))
record_path=author/'native-repeat2-final-corrected/native-build-record.json'
r=b.parse_json(b.read(record_path))
b.ART=OUT;b.init=lambda:None
binding,inventory=b.verify_rootfs(label,'actual-repeat2')
assert binding['oci_config_sha256']==r['oci_config_sha256'] and binding['oci_manifest_sha256']==r['oci_manifest_sha256']
assert b.sha(json.dumps(inventory,sort_keys=True).encode())==r['rootfs_inventory_sha256']
rootfs=b.SCRATCH/label/'rootfs';files=b.expected_files()
for m in b.MODULES:
    assert b.module_output_join(rootfs,m,files['inputs/php-8.5.8.tar.xz'],files['inputs/redis-6.3.0.tgz'])==r['modules'][m],m
for group in ['native_files','native_dependencies','configuration']:
    for item in r[group]:assert inventory[item['path'][1:]]=={k:item[k] for k in ['type','sha256','target'] if k in item}
for item in r['evidence']['loader_configuration']:
    assert inventory[item['path'][1:]]=={k:item[k] for k in ['type','sha256','target'] if k in item}
metadata=b.parse_json(b.read(b.SCRATCH/label/'metadata.json'))
assert b.native_output_provenance(binding,r['source_free_check'],metadata)==r['evidence']['oci_binding']
assert r['source_free_check']==first['source_free_check']
assert r['evidence']['output_validator_sha256']==b.sha(b.read(ROOT/'scripts/hybrid/build-native-authority.py'))
assert r['evidence']['output_schema_sha256']==b.sha(b.read(ROOT/'scripts/hybrid/native-build-record.schema.json'))
b.ART=author
probe,proof=b.verified_probe_features(label,r['image_id'])
assert probe==r['compiled_features'] and proof==r['evidence']['runtime_probes']
assert b.check_runtime_probe(probe,r['configuration'],[*b.MODULES,'sodium'])==r['evidence']['package_compatibility']
hist=r['evidence']['live_native_history'];builder=hist['builder']
_,raw,_=b.retained_command(author,'native-repeat2-final-corrected-native-history',['docker','buildx','history','inspect','--builder',builder['name'],'--format','json',hist['build_ref'].split('/')[-1]])
assert b.parse_json(raw)==hist['history']
assert builder['name']==b.REPEAT_BUILDER and builder['container_id']!=first['builder']['container_id']
assert builder['volume']!=first['builder']['volume'] and builder['config_sha256']==b.BUILDKIT_CONFIG
fresh=b.parse_json(b.read(run/(label+'-prebuild')/'fresh-state-binding.json'))
assert fresh['builder']==builder and fresh['old_builder_preserved']==b.BUILDER_CONTAINER
assert fresh['compile_context']==r['source_free_check'] and fresh['fresh_no_cache_filter']==['native-build','cli-candidate']
node_path=b.SCRATCH/'repeat-owned-2/buildx/instances'/b.REPEAT_BUILDER
assert b.sha(b.read(node_path))==fresh['isolated_instance_sha256']
node=b.parse_json(b.read(node_path))
assert node['Name']==b.REPEAT_BUILDER and node['Driver']=='docker-container' and len(node['Nodes'])==1
assert node['Nodes'][0]['Endpoint']=='unix:///var/run/docker.sock'
_,raw,_=b.retained_command(run,label+'-container',['docker','container','inspect','buildx_buildkit_'+b.REPEAT_BUILDER+'0'])
containers=b.parse_json(raw);assert len(containers)==1
c=containers[0]
assert c['Id']==builder['container_id'] and c['Image']==builder['image_id'] and c['State']['Running']
assert c['Config']['Image']==builder['image'] and not c['HostConfig']['Binds'] and not c['HostConfig']['PortBindings']
assert len(c['Mounts'])==1 and c['Mounts'][0]['Type']=='volume' and c['Mounts'][0]['Name']==builder['volume'] and c['Mounts'][0]['Destination']=='/var/lib/buildkit'
_,raw,_=b.retained_command(run,label+'-volume',['docker','volume','inspect',builder['volume']])
assert b.parse_json(raw)==[fresh['volume']]
absence=b.parse_json(b.read(run/'commands'/(label+'-absence-volume')/'command.json'))
assert absence['argv']==['docker','volume','inspect',builder['volume']] and absence['exit_code']==1
assert b.read(run/'commands'/(label+'-absence-volume')/'stdout',absence['stdout_sha256']).strip()==b'[]'
assert b'no such volume' in b.read(run/'commands'/(label+'-absence-volume')/'stderr',absence['stderr_sha256']).lower()
build,_,_=b.retained_command(run,label)
assert build==r['commands'][0] and build['argv'][build['argv'].index('--builder')+1]==b.REPEAT_BUILDER
assert '--network=none' in build['argv'] and build['argv'][build['argv'].index('--no-cache-filter')+1]=='native-build,cli-candidate'
assert build['environment']['BUILDX_CONFIG']==str(b.SCRATCH/'repeat-owned-2/buildx')
assert build['environment']['DOCKER_CONFIG']==str(b.SCRATCH/'repeat-owned-2/docker-config')
result=b.parse_json(b.read(run/label/'result.json'));assert result['exit_code']==0 and result['fresh_builder']==builder
comparison=b.compare_native_bytes(first,r)
assert comparison['native_bytes_equal'] and not comparison['differences']
assert b.parse_json(b.read(author/'native-repeat2-comparison.json'))==comparison
assert first['evidence']['recursive_elf']==r['evidence']['recursive_elf']
assert first['evidence']['distro']==r['evidence']['distro']
assert first['evidence']['inherited_toolchain_headers']==r['evidence']['inherited_toolchain_headers']
import jsonschema
jsonschema.Draft202012Validator(b.parse_json(b.read(ROOT/'scripts/hybrid/native-build-record.schema.json'))).validate(r)
(OUT/'repeat-checks.json').write_text(json.dumps({'first_record_sha256':b.sha(b.read(author/'native-first-final-3/native-build-record.json')),
    'repeat_record_sha256':b.sha(b.read(record_path)),'repeat_image_id':r['image_id'],
    'repeat_manifest_sha256':r['oci_manifest_sha256'],'repeat_builder':builder,
    'fresh_state_evidence_sha256':b.sha(b.read(run/(label+'-prebuild')/'fresh-state-binding.json')),
    'successful_actual_repeat':True,'modules':len(r['modules']),'retained_probe_count':len(proof['container_ids']),
    'comparison':comparison,'actual_reviewer_docker_build_php_commands':0,
    'scope':'Separate fresh owned state and isolated config authenticated; actual repeat OCI/rootfs, module joins, native/config/loader hashes, exact LLB/history, five constrained diagnostic outputs and historical closure checked; comparison rederived from independently bound actual bytes'},indent=2)+'\n')
print('Independent fresh repeat and actual native byte comparison PASS')
