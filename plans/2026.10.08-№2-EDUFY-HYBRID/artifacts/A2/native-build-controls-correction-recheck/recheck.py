#!/usr/bin/env python3
"""Independent, read-only source/evidence recheck; Docker/native paths are inert."""
import ast
import copy
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
from unittest.mock import patch

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-build-controls-correction-recheck'
TMP = ROOT / 'storage/hybrid/native-controls-correction-recheck-fab37d'
AUTHOR = PLAN / 'artifacts/A2/native-build-controls-correction'
OLD = PLAN / 'artifacts/A2/native-sourcefree-build-implementation'
RESULTS = []
HOST = []

def digest(raw):
    return hashlib.sha256(raw).hexdigest()

def save(name, value):
    path = OUT / name
    assert path.is_relative_to(OUT)
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, indent=2, sort_keys=True) + '\n')

def authenticate():
    pins = {
        PLAN / 'execution/A2-native-build-controls-correction.md': '0284cc2adb7def7083d3a31c7d391ed00149cf6b2e7878c3876129aff79ca3f2',
        AUTHOR / 'terminal-result.json': '2c1e11ae29971a3a384a987a6c9f55ade5f4ae20b4e56f1136e9b490129bccad',
        AUTHOR / 'evidence-index.json': '9ad38b1fdade0262dbddf76be6a121687d113ab789e227e041067eea821190ff',
        OLD / 'checkpoint-evidence-index.json': '76bef7177d70840e6aa17bc9983385a79f4e3899d8e91d13726ba352f0a5cc9c',
    }
    for base, index, count in [(AUTHOR, 'evidence-index.json', 682), (OLD, 'checkpoint-evidence-index.json', 224)]:
        values = json.loads((base / index).read_text())
        assert len(values) == count
        for name, expected in values.items():
            pins[base / name] = expected
    sources = json.loads((AUTHOR / 'frozen-code.json').read_text())
    for name, expected in sources.items():
        pins[ROOT / name] = expected
        pins[AUTHOR / 'after' / name] = expected
    before = json.loads((AUTHOR / 'before.json').read_text())['source_pins']
    for name, expected in before.items():
        pins[AUTHOR / 'before' / name] = expected
    initial = PLAN / 'execution/A2-native-build-initial-controls-review.md'
    assert digest(initial.read_bytes()).startswith('f224f431')
    initial_terminal = PLAN / 'artifacts/A2/native-build-initial-controls-review/terminal-result.json'
    assert digest(initial_terminal.read_bytes()).startswith('8a7779f7')
    pins[initial] = digest(initial.read_bytes())
    pins[initial_terminal] = digest(initial_terminal.read_bytes())
    for name in ['status.json', 'handoff.md', 'execution/A2-native-sourcefree-build-source-lease.json']:
        pins[PLAN / name] = digest((PLAN / name).read_bytes())
    for name in ['architecture/authority/php-cli-startup-v1.json', 'architecture/manifests/launches.json', 'scripts/hybrid/artifacts.py', 'scripts/hybrid/primary-launch.py']:
        pins[ROOT / name] = digest((ROOT / name).read_bytes())
    for name, expected in pins.items():
        assert digest(name.read_bytes()) == expected, str(name)
    return pins, sources, before

def reject(name, fn, reason=None):
    try:
        fn()
    except (ValueError, OSError, KeyError) as error:
        if reason:
            assert reason in str(error), (name, str(error))
        RESULTS.append({'name': name, 'result': 'reject', 'type': type(error).__name__, 'reason': str(error)})
        return
    raise AssertionError(name + ' unexpectedly passed')

def okay(name, detail=None):
    RESULTS.append({'name': name, 'result': 'pass', 'detail': detail})

def main():
    assert Path.cwd() == ROOT
    assert not TMP.exists() and not TMP.is_symlink()
    protected, sources, before = authenticate()
    save('before-protected.json', {str(p.relative_to(ROOT)): v for p, v in protected.items()})
    TMP.mkdir(parents=True, mode=0o700)
    for sub in ['home', 'tmp']:
        (TMP / sub).mkdir()
    save('write-scope.json', {'allowed_artifacts': str(OUT), 'allowed_scratch': str(TMP), 'source_and_author_evidence_readonly': True,
                            'docker_network_native_php_db_resources_created': 0})
    spec = importlib.util.spec_from_file_location('independent_native', ROOT / 'scripts/hybrid/build-native-authority.py')
    b = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(b)
    original_scratch = b.SCRATCH
    b.ART = OUT
    for name in ['manifest.json', 'config.json']:
        (OUT / 'official-base').mkdir(exist_ok=True)
        shutil.copyfile(AUTHOR / 'official-base' / name, OUT / 'official-base' / name)
    def safe_init():
        assert Path.cwd() == ROOT
        assert b.ART.is_relative_to(OUT)
    b.init = safe_init
    def owned(path):
        if not (path == OUT or path.is_relative_to(OUT) or path == TMP or path.is_relative_to(TMP)):
            raise ValueError('reviewer write outside own lane')
        b.safe_directory(path.parent)
        return path
    b.owned = owned
    env = {'PATH': '/usr/bin:/bin', 'HOME': str(TMP / 'home'), 'TMPDIR': str(TMP / 'tmp'), 'LC_ALL': 'C'}
    def host(label, argv, **kwargs):
        assert argv[0] in ['gpgv', 'dpkg-deb', '/usr/lib/apt/apt-helper'], argv
        assert label not in [v['label'] for v in HOST]
        proc = subprocess.run(argv, cwd=ROOT, env=env, capture_output=True, timeout=90)
        folder = OUT / 'commands' / label
        folder.mkdir(parents=True)
        (folder / 'stdout').write_bytes(proc.stdout)
        (folder / 'stderr').write_bytes(proc.stderr)
        item = {'label': label, 'argv': argv, 'cwd': str(ROOT), 'environment': env, 'exit': proc.returncode,
                'stdout_sha256': digest(proc.stdout), 'stderr_sha256': digest(proc.stderr)}
        HOST.append(item)
        save('commands/' + label + '/command.json', item)
        assert proc.returncode == 0, item
        return proc.returncode, proc.stdout
    b.command = host
    # Genuine signed60/18layers/9192subjects/base11 rederivation, with no mocks in validators.
    receipt = b.context()
    files = b.expected_files()
    assert len(files) == 24 and len([p for p in files if p.startswith('inputs/conf.d/')]) == 16
    assert digest(files['inputs/build-extensions.sh']) == b.PINS['build-extensions.sh']
    acquired = b.validate_acquisition('acquisition', 'independent-positive', receipt)
    assert len(acquired['package_validations']) == 60 and acquired['base']['inherited_layer_count'] == 11
    okay('genuine-complete-acquisition', {'packages': 60, 'layers': 18, 'subjects': 9192, 'base_layers': 11,
                                     'host_command_count': len(HOST), 'context_files': 24, 'ini_files': 16})
    print('Genuine signed acquisition passed.', flush=True)
    binding = b.oci(original_scratch / 'acquisition/oci')
    projected = b.layer_inventory(original_scratch / 'acquisition/oci', binding['manifest'])
    localraw = b.read(original_scratch / 'acquisition/rootfs/provenance.json')
    local = b.parse_json(localraw)
    lock = acquired['validated_lock']
    # Lock byte pin must be checked before rootfs, GPG or build contact.
    fake_art = TMP / 'lock-art'
    (fake_art / 'acquisition').mkdir(parents=True)
    variants = {'only-release': {'inrelease_sha256': b.INRELEASE}, 'extra-field': dict(lock, claimed=True),
                'no-packages': dict(lock, packages=[]), 'changed-config': dict(lock, oci_config_sha256='f' * 64)}
    v = copy.deepcopy(lock); v['packages'][0]['filename'] = 'pool/other.deb'; variants['changed-filename'] = v
    for name, value in variants.items():
        (fake_art / 'acquisition/debian-lock.json').write_text(json.dumps(value))
        with patch.object(b, 'ACQUISITION_ART', fake_art), patch.object(b, 'command') as sentinel, patch.object(b, 'verify_rootfs') as rootfs:
            reject('native-lock-' + name, lambda: b.build('inert-' + name, 'cli-candidate', 'none'), 'hash mismatch')
            sentinel.assert_not_called(); rootfs.assert_not_called()
    # Return-path fixture independently redirects actual helper input, then checks native entry.
    prep = b.preparer()
    fixture = TMP / 'payload'
    fixture.mkdir()
    for name in ['Dockerfile.proposed', 'build-extensions.sh']:
        (fixture / name).write_bytes(b.read(b.REVIEWED / name))
    (fixture / 'build-extensions.sh').write_bytes((fixture / 'build-extensions.sh').read_bytes() + b'\n# fresh peer marker\n')
    prep.OUT = fixture
    with patch.object(b, 'preparer', return_value=prep), patch.object(b, 'command') as sentinel:
        reject('native-returned-helper-pin', lambda: b.build('inert-payload', 'cli-candidate', 'none'), 'consumed build-extensions.sh')
        sentinel.assert_not_called()
    # Signed package data and complete final lock comparison.
    release = b.read(OLD / 'acquisition/InRelease')
    packagesraw = b.read(OLD / 'acquisition/Packages')
    entries = b.verified_package_index(release, packagesraw)
    reject('changed-signed-index', lambda: b.verified_package_index(release, packagesraw[:-1]), 'signed package index')
    package = lock['packages'][9]
    fields = {'Package': package['name'], 'Version': package['version'], 'Architecture': package['architecture']}
    debraw = b.read(original_scratch / 'acquisition/rootfs/var/cache/apt/archives' / package['local_filename'])
    for name, key, val in [('name', 'Package', 'peer-missing'), ('version', 'Version', '0:peer'), ('arch', 'Architecture', 'riscv64')]:
        f = dict(fields, **{key: val})
        reject('package-' + name, lambda f=f: b.checked_package(debraw, f, entries, package['local_filename']))
    reject('package-byte', lambda: b.checked_package(debraw[:-1], fields, entries, package['local_filename']))
    key = (package['name'], package['version'], package['architecture'])
    for name, field, val in [('size', 'Size', str(len(debraw) + 1)), ('hash', 'SHA256', 'f' * 64), ('filename', 'Filename', '../escape.deb')]:
        changed = dict(entries); changed[key] = dict(entries[key], **{field: val})
        reject('package-signed-' + name, lambda changed=changed: b.checked_package(debraw, fields, changed, package['local_filename']))
    # Duplicate/path/hash/protocol/predicate controls use complete retained statement.
    for name, modify in [
        ('duplicate', lambda v: v['subject'].append(copy.deepcopy(v['subject'][12]))),
        ('path', lambda v: v['subject'][12].__setitem__('name', '/absolute')),
        ('hash', lambda v: v['subject'][12]['digest'].__setitem__('sha256', 'e' * 64)),
        ('omission', lambda v: v['subject'].pop(12)),
        ('protocol', lambda v: v.__setitem__('_type', 'peer')),
        ('arbitrary-predicate', lambda v: v['predicate']['runDetails']['builder'].__setitem__('id', 'peer')),
        ('extra-layer-exemption', lambda v: v['predicate']['runDetails']['metadata']['buildkit_metadata']['layers'].__setitem__('peer:0', [])),
    ]:
        value = copy.deepcopy(local); modify(value)
        reject('provenance-' + name, lambda value=value: b.local_provenance(json.dumps(value).encode(), projected, binding))
    changed = copy.deepcopy(binding)
    changed['attestation']['predicate']['runDetails']['metadata']['buildkit_metadata']['layers']['step8:0'][0].reverse()
    reject('provenance-derived-layers-order', lambda: b.local_provenance(localraw, projected, changed))
    # In-memory read overlay: authentic retained OCI bytes stay untouched; substitutions are independently rehashed.
    original_read = b.read
    layout = original_scratch / 'acquisition/oci'
    def overlay_oci(name, modify):
        overlay = {}
        outer = b.parse_json(original_read(layout / 'index.json'))
        platform = b.parse_json(b.blob(layout, outer['manifests'][0]))
        manifest = b.parse_json(b.blob(layout, platform['manifests'][0]))
        config = b.parse_json(b.blob(layout, manifest['config']))
        def rehash(desc, value):
            raw = json.dumps(value, separators=(',', ':')).encode()
            desc = dict(desc, digest='sha256:' + digest(raw), size=len(raw))
            overlay[layout / 'blobs/sha256' / desc['digest'][7:]] = raw
            return desc
        modify(outer, platform, manifest, config)
        manifest['config'] = rehash(manifest['config'], config)
        platform['manifests'][0] = rehash(platform['manifests'][0], manifest)
        if name.startswith('diffid-'):
            platform['manifests'][1]['annotations']['vnd.docker.reference.digest'] = platform['manifests'][0]['digest']
        outer['manifests'][0] = rehash(outer['manifests'][0], platform)
        overlay[layout / 'index.json'] = json.dumps(outer).encode()
        def read_overlay(path, expected=None):
            if path not in overlay:
                return original_read(path, expected)
            raw = overlay[path]
            if expected and digest(raw) != expected:
                raise ValueError('overlay hash mismatch')
            return raw
        with patch.object(b, 'read', side_effect=read_overlay):
            reject('oci-' + name, lambda: b.oci(layout))
    overlay_oci('diffid-count', lambda o, p, m, c: c['rootfs']['diff_ids'].append('sha256:' + '1' * 64))
    overlay_oci('diffid-order', lambda o, p, m, c: c['rootfs']['diff_ids'].reverse())
    overlay_oci('diffid-hash', lambda o, p, m, c: c['rootfs']['diff_ids'].__setitem__(8, 'sha256:' + '1' * 64))
    overlay_oci('reference', lambda o, p, m, c: p['manifests'][1]['annotations'].__setitem__('vnd.docker.reference.digest', 'sha256:' + '1' * 64))
    overlay_oci('descriptor-size', lambda o, p, m, c: p['manifests'][1].__setitem__('size', p['manifests'][1]['size'] + 2))
    overlay_oci('wrapper-extra', lambda o, p, m, c: o['manifests'].append(copy.deepcopy(o['manifests'][0])))
    descriptor = binding['manifest']['layers'][7]
    with patch.object(b, 'read', side_effect=lambda p, d=None: b'peer altered layer' if p == layout / 'blobs/sha256' / descriptor['digest'][7:] and not d else original_read(p, d)):
        # Actual blob read includes expected hash; use an owned independent literal blob fixture instead.
        blob_layout = TMP / 'blob-fixture'
        (blob_layout / 'blobs/sha256').mkdir(parents=True)
        (blob_layout / 'blobs/sha256' / descriptor['digest'][7:]).write_bytes(b'peer altered layer')
        reject('oci-layer-blob-hash', lambda: b.blob(blob_layout, descriptor))
    # Base and keyring binding controls substitute only runtime inputs/read views.
    value = copy.deepcopy(binding); value['computed_diff_ids'][5] = 'sha256:' + '2' * 64
    reject('base-uncompressed-prefix', lambda: b.verify_base('acquisition', value, 'peer-base-prefix'))
    raw_config = original_read(OUT / 'official-base/config.json')
    with patch.object(b, 'read', side_effect=lambda p, d=None: original_read(p, d) if p != OUT / 'official-base/config.json' else (_ for _ in ()).throw(ValueError('independent config byte hash mismatch'))):
        reject('base-config-pin', lambda: b.verify_base('acquisition', binding, 'peer-base-config'))
    keypath = original_scratch / 'acquisition/rootfs/usr/local/share/edufy-native-authority/debian-archive-keyring.gpg'
    with patch.object(b, 'read', side_effect=lambda p, d=None: original_read(p, d) + b'peer' if p == keypath else original_read(p, d)):
        reject('base-retained-keyring', lambda: b.verify_base('acquisition', binding, 'peer-retained-keyring'), 'trusted base keyring')
    currentkey = original_scratch / 'acquisition/rootfs/usr/share/keyrings/debian-archive-keyring.pgp'
    with patch.object(b, 'read', side_effect=lambda p, d=None: original_read(p, d) + b'peer' if p == currentkey else original_read(p, d)):
        reject('base-current-keyring', lambda: b.verify_base('acquisition', binding, 'peer-current-keyring'), 'trusted base keyring')
    raw, chain = b.rooted_file(original_scratch / 'acquisition/rootfs', 'usr/share/keyrings/debian-archive-keyring.gpg')
    alteredchain = copy.deepcopy(chain); alteredchain[-2]['target'] = 'peer.pgp'
    with patch.object(b, 'rooted_file', return_value=(raw, alteredchain)):
        reject('base-keyring-path-chain', lambda: b.verify_base('acquisition', binding, 'peer-keyring-chain'), 'trusted base keyring')
    print('Finite lock/package/provenance/OCI/base substitutions passed.', flush=True)
    # Missing-proof native gate: original signed acquisition is genuinely rederived again;
    # only Docker inspections are replayed from authenticated retained records, never queried.
    replay = {
        ('docker', 'container', 'inspect'): AUTHOR / 'commands/controls-builder-final-builder-container/stdout',
        ('docker', 'image', 'inspect'): AUTHOR / 'commands/controls-builder-final-builder-image/stdout',
        ('docker', 'buildx', 'inspect'): AUTHOR / 'commands/controls-builder-final-builder-node/stdout',
    }
    build_calls = []
    def guarded(label, argv, **kwargs):
        if argv[:3] == ['docker', 'buildx', 'build']:
            build_calls.append(argv)
            raise AssertionError('native command should not be reached')
        if tuple(argv[:3]) in replay:
            okay('retained-inspection-replay-' + label, {'argv': argv, 'live_query': False})
            return 0, replay[tuple(argv[:3])].read_bytes()
        return host(label, argv, **kwargs)
    assert not (original_scratch / 'offline-cache-probe').exists()
    with patch.object(b, 'command', side_effect=guarded):
        reject('genuine-native-missing-offline-proof', lambda: b.build('peer-real-missing', 'cli-candidate', 'none'), 'offline acquisition consumption is unresolved')
    assert not build_calls
    # Different unsupported compile targets/network/cache must never touch a command.
    for name, target, network, kw in [('native-stage', 'native-build', 'none', {}), ('network', 'cli-candidate', 'default', {}),
                                     ('cache-selector', 'cli-candidate', 'none', {'extra': ['--cache-from=peer']}),
                                     ('all-no-cache', 'cli-candidate', 'none', {'no_cache': True}),
                                     ('unknown-target', 'peer', 'none', {})]:
        with patch.object(b, 'command') as sentinel, patch.object(b, 'native_gate') as gate:
            reject('entry-' + name, lambda target=target, network=network, kw=kw: b.build('inert-' + name, target, network, **kw))
            sentinel.assert_not_called(); gate.assert_not_called()
    # Read actual provenance networks; a copied networked original fails before history contact.
    metadata = b.parse_json(b.read(original_scratch / 'acquisition/metadata.json'))
    with patch.object(b, 'command') as sentinel:
        reject('copied-networked-export', lambda: b.verify_consumed_cache(acquired, metadata, 'peer-copied-export'), 'networked RUN')
        sentinel.assert_not_called()
    # Conditional future proof seam. This is a finite synthetic history/consumption fixture,
    # explicitly not evidence of actual offline acquisition or a native output.
    simulated = copy.deepcopy(acquired)
    simulated['acquisition_exec_networks'] = {k: 2 for k in simulated['acquisition_exec_networks']}
    history = b.parse_json((AUTHOR / 'commands/history-readback-2/stdout').read_bytes())
    with patch.object(b, 'command', return_value=(0, json.dumps(history).encode())) as cmd:
        b.verify_consumed_cache(simulated, metadata, 'peer-conditional-cache-positive')
        assert cmd.call_args.args[1][-1] == metadata['buildx.build.ref'].split('/')[-1]
    okay('conditional-consumed-history-positive', {'synthetic_networks': True, 'actual_offline_proof': False})
    for name, mutate in [('wrong-target', lambda h: h.__setitem__('Target', 'cli-candidate')),
                         ('wrong-context', lambda h: h.__setitem__('Context', 'peer/context')),
                         ('unfinished', lambda h: h.__setitem__('Status', 'error')),
                         ('unbound-output', lambda h: h.__setitem__('Attachments', [])),
                         ('duplicated-output', lambda h: h['Attachments'].append(copy.deepcopy(h['Attachments'][0])))]:
        value = copy.deepcopy(history); mutate(value)
        with patch.object(b, 'command', return_value=(0, json.dumps(value).encode())):
            reject('history-' + name, lambda: b.verify_consumed_cache(simulated, metadata, 'peer-' + name))
    for name, mutate in [('wrong-wrapper', lambda m: m['containerimage.descriptor'].__setitem__('digest', 'sha256:' + '3' * 64)),
                         ('wrong-builder', lambda m: m.__setitem__('buildx.build.ref', 'peer/node/' + 'a' * 25))]:
        value = copy.deepcopy(metadata); mutate(value)
        with patch.object(b, 'command') as sentinel:
            reject('consumed-' + name, lambda: b.verify_consumed_cache(simulated, value, 'peer-' + name))
            sentinel.assert_not_called()
    # CLI offline operation has only acquisition target; no compile API is exposed there.
    with patch.object(sys, 'argv', ['helper', 'offline-experiment']), patch.object(b, 'build', return_value=0) as route:
        b.main()
        route.assert_called_once_with('offline-cache-probe', 'acquisition', 'none')
    okay('offline-cli-acquisition-only-inert-routing')
    # Future accepted gate can reach one exact native command. The gate is an inert
    # fixture here; its actual implementation was separately exercised above.
    order = []
    def future_gate(label, rec):
        assert rec == receipt
        order.append('complete-gate')
    def native_sentinel(label, argv, **kwargs):
        order.append('inert-native-command')
        assert argv[argv.index('--target') + 1] == 'cli-candidate'
        assert '--network=none' in argv
        assert argv[argv.index('--no-cache-filter') + 1] == 'native-build,cli-candidate'
        assert argv[argv.index('--builder') + 1] == b.BUILDER
        save('future-native-inert-command.json', {'argv': argv, 'executed': False, 'conditional_gate_fixture': True})
        return 0, b''
    with patch.object(b, 'SCRATCH', TMP), patch.object(b, 'context', return_value=receipt), patch.object(b, 'native_gate', side_effect=future_gate), patch.object(b, 'command', side_effect=native_sentinel):
        assert b.build('peer-future-native', 'cli-candidate', 'none') == 0
    assert order == ['complete-gate', 'inert-native-command']
    okay('conditional-native-positive-executable', {'order': order, 'actual_compile': False, 'actual_offline_proof': False})
    # Every build-command construction is inside build(); unknown target paths reject.
    tree = ast.parse((ROOT / 'scripts/hybrid/build-native-authority.py').read_text())
    funcs = {n.name: n for n in tree.body if isinstance(n, ast.FunctionDef)}
    native = ast.get_source_segment((ROOT / 'scripts/hybrid/build-native-authority.py').read_text(), funcs['build'])
    assert native.index('native_gate(') < native.index("['docker', 'buildx', 'build'")
    okay('all-build-command-construction-gated-source-inspection')
    for path, expected in protected.items():
        assert digest(path.read_bytes()) == expected, str(path)
    save('after-protected.json', {str(p.relative_to(ROOT)): v for p, v in protected.items()})
    save('results.json', {'controls': RESULTS, 'host_commands': HOST, 'source_sha256': sources, 'original_source_sha256': before,
                         'protected_files_verified': len(protected), 'author682_unchanged': True, 'old224_unchanged': True,
                         'native_docker_network_php_db_execution': 0, 'remaining_actual_offline_proof': True})
    print(f'PASS: {len(RESULTS)} independent outcomes; {len(HOST)} actual host-only commands; protected bytes unchanged.', flush=True)

if __name__ == '__main__':
    main()
