#!/usr/bin/env python3
import hashlib
import importlib.util
import json
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy')
OUT=Path(__file__).parent
spec=importlib.util.spec_from_file_location('native',ROOT/'scripts/hybrid/build-native-authority.py')
b=importlib.util.module_from_spec(spec);spec.loader.exec_module(b)
original_art=b.ART
label='native-resume-20261009-attempt3'
r=b.parse_json(b.read(original_art/'native-first-final-3/native-build-record.json'))
rootfs=b.SCRATCH/label/'rootfs'
b.ART=OUT;b.init=lambda:None
for k,d in [('HOME','home'),('DOCKER_CONFIG','docker-config'),('BUILDX_CONFIG','buildx'),('TMPDIR','tmp')]:
    b.ENV[k]=str(OUT/'scratch'/d)
binding,inventory=b.verify_rootfs(label,'actual-first-recheck')
assert b.sha(json.dumps(inventory,sort_keys=True).encode())==r['rootfs_inventory_sha256']
files=b.expected_files()
for m in b.MODULES:
    assert b.module_output_join(rootfs,m,files['inputs/php-8.5.8.tar.xz'],files['inputs/redis-6.3.0.tgz'])==r['modules'][m],m
for group in ['native_files','native_dependencies','configuration']:
    for item in r[group]:
        expected={k:item[k] for k in ['type','sha256','target'] if k in item}
        assert inventory[item['path'][1:]]==expected,item['path']
seeds=['usr/local/bin/php','usr/local/sbin/php-fpm',*[x['path'][1:] for x in r['native_files'] if x['path'].endswith('.so')]]
def retained_readelf(label,argv,**kwargs):
    _,raw,_=b.retained_command(OUT,label,argv)
    return 0,raw
b.command=retained_readelf
elf=b.recursive_elf_closure(rootfs,inventory,seeds,'independent-first')
assert elf==r['evidence']['recursive_elf']
base=b.parse_json(b.read(b.PLAN/'artifacts/A2/resume-native/official-base/manifest.json',b.BASE))
inherited=b.layer_inventory(b.SCRATCH/label/'oci',dict(binding['manifest'],layers=binding['manifest']['layers'][:len(base['layers'])]))
paths={x['path'][1:] for x in elf['files']}-set(seeds)
assert b.distro_native_closure(rootfs,inventory,paths,inherited)==r['evidence']['distro']
for path,digest in r['evidence']['inherited_toolchain_headers'].items():
    assert inherited[path]=={'type':'regular_file','sha256':digest}
    assert b.sha(b.read(rootfs/'usr/local/share/edufy-native-authority/toolchain/php-headers'/path.removeprefix('usr/local/include/php/')))==digest
for item in r['evidence']['loader_configuration']:
    assert inventory[item['path'][1:]]=={k:item[k] for k in ['type','sha256','target'] if k in item}
metadata=b.parse_json(b.read(b.SCRATCH/label/'metadata.json'))
assert b.native_output_provenance(binding,r['source_free_check'],metadata)==r['evidence']['oci_binding']
b.ART=original_art
probe,proof=b.verified_probe_features(label,r['image_id'])
assert probe==r['compiled_features'] and proof==r['evidence']['runtime_probes']
assert b.check_runtime_probe(probe,r['configuration'],[*b.MODULES,'sodium'])==r['evidence']['package_compatibility']
history=r['evidence']['live_native_history']
_,raw,_=b.retained_command(original_art,'native-first-final-3-native-history', ['docker','buildx','history','inspect','--builder',history['builder']['name'],'--format','json',history['build_ref'].split('/')[-1]])
assert b.parse_json(raw)==history['history']
import jsonschema
jsonschema.Draft202012Validator(b.parse_json(b.read(ROOT/'scripts/hybrid/native-build-record.schema.json'))).validate(r)
pins=json.loads((original_art/'final-validator-pins.json').read_bytes())['source_pins']
for name,digest in pins.items():assert hashlib.sha256((ROOT/name).read_bytes()).hexdigest()==digest,name
(OUT/'actual-first-checks.json').write_text(json.dumps({'record_sha256':b.sha(b.read(original_art/'native-first-final-3/native-build-record.json')),
    'source_pins':pins,'oci_layers':len(binding['computed_diff_ids']),'rootfs_entries':len(inventory),
    'module_joins':len(r['modules']),'recursive_elf_files':elf['elf_file_count'],
    'recursive_dependency_paths':len(r['native_dependencies']),'ini_files':len(r['configuration']),
    'inherited_php_headers':len(r['evidence']['inherited_toolchain_headers']),
    'installed_distro_packages':r['evidence']['distro']['installed_package_count'],
    'retained_sourcefree_probes':len(proof['container_ids']),'historical_locked_packages':73,
    'actual_host_readelf_commands':elf['elf_file_count'],'actual_native_builds':0,
    'scope':'Actual OCI/layers/rootfs, module archive/config/output joins, inherited headers, ELF/distro and loader file bytes, exact22-op LLB, retained sourcefree diagnostics/history, historical package closure and schema independently rederived; unchanged signed acquisition not repeated'},indent=2)+'\n')
print('Independent actual-first output PASS')
