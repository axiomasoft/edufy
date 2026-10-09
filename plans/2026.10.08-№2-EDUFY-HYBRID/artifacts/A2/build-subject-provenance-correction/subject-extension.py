# Proposed extension; composed into artifacts.py in memory by make-patch.py.
_BUILD_SUBJECT_EPOCH = object()
_BUILD_SUBJECTS = {}
_BUILD_REPLAY_ROOT = 'storage/hybrid/build-subject-provenance-correction/replays'


def _replay_projection(mode, input_path, output, writable_root, readonly_inputs):
    result = target_php([str(ROOT / 'scripts/hybrid/composer-projection.php'), '--mode', mode,
        '--project', str(ROOT), '--input', str(input_path), '--output', str(output),
        '--composer', '/usr/bin/composer'], writable_root, {}, readonly_inputs=readonly_inputs)
    require(result.returncode == 0, 'Build provenance Composer replay failed: ' + result.stderr[-1000:])
    payload = json.loads(next(line for line in reversed(result.stdout.splitlines()) if line.startswith('{')))
    payload['target_image'] = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
    return payload


def verified_build_subject(root, *, php='target'):
    """Private current-epoch integrity subject; grants no source/launch acceptance."""
    from types import MappingProxyType
    require(php == 'target', 'Build provenance requires pinned target tooling')
    root = local(root)
    receipt_bytes = (root / 'artifact.json').read_bytes()
    receipt = json.loads(receipt_bytes)
    schema = receipt.get('schema_version')
    require(type(schema) is int and schema in {0, 1}, 'Build subject schema')
    require(receipt.get('source_gate_state') == ('quarantined' if schema == 0 else 'accepted'), 'Build subject gate state')
    inventory = file_inventory(root)
    inventory.pop('artifact.json')
    require(inventory == receipt['files'], 'Artifact file inventory mismatch (extra, missing or changed file)')
    rev = revision(receipt['revision'])
    manifests = {name: document(rev, name) for name in INPUT_MANIFESTS}
    runtime = receipt['runtime']
    require(runtime in manifests['artifacts']['profiles'], 'Unknown build runtime')
    expected = manifests['artifacts']['profiles'][runtime]
    spec = read_json(root / 'runtime/source.json')
    require(build_projection('source', spec) == build_projection('source', expected), 'Committed source manifest differs')
    composition = selected_composition(manifests['composition'], runtime)
    require(read_json(root / 'runtime/composition.json') == composition, 'Committed process composition differs')
    profile = next((p for p in manifests['profiles']['profiles'] if p['id'] == runtime), None)
    require(profile and expected['modules'] == profile['modules'], 'Committed runtime module ownership differs')
    roles = profile['process_roles']
    require(isinstance(roles, list) and all(isinstance(role, str) for role in roles)
        and len(set(roles)) == len(roles) and set(roles) == set(composition['profiles'][runtime]['processes']),
        'Committed process pair drift')
    require(receipt.get('allowed_processes') == roles, 'Committed allowed processes differ')
    require(set(receipt['process_composition_sha256']) == set(roles), 'Process hash role set differs')
    require(set(receipt['input_manifest_sha256']) == set(INPUT_MANIFESTS), 'Build input manifest keys')
    for name, value in manifests.items():
        require(receipt['input_manifest_sha256'][name] == digest(canonical(build_projection(name, value))),
                'Committed build input manifest differs: ' + name)
    contracts = {'schema_version': 1, 'contracts': [c for c in contracts_entries(manifests['contracts']) if runtime in c['consumers']]}
    require(read_json(root / 'runtime/contracts.json') == contracts, 'Committed contract provenance differs')
    require(receipt['root_lock_sha256'] == digest(committed(rev, 'composer.lock')), 'Committed root lock differs')
    require((ROOT / 'scripts/hybrid/composer-projection.php').read_bytes() == committed(rev, 'scripts/hybrid/composer-projection.php'),
            'Committed Composer projection tool differs')
    source_bytes = {}
    for source in expected['source_files']:
        path = str(safe_relative(source['path']))
        require(path not in source_bytes, 'Duplicate committed source path')
        data = committed(rev, path)
        require(digest(data) == source['sha256'] and inventory.get(path) == source['sha256'], 'Committed source bytes differ: ' + path)
        source_bytes[path] = data
    packages_doc = read_json(root / 'runtime/packages.json')
    packages = packages_doc['packages']
    replay_base = local(_BUILD_REPLAY_ROOT, exists=False)
    replay_base.mkdir(parents=True, exist_ok=True)
    work = replay_base / ('replay-' + uuid.uuid4().hex)
    work.mkdir()
    try:
        original = work / 'original'
        plan_root = work / 'plan'
        fresh = work / 'build'
        for directory in (original, plan_root, fresh): directory.mkdir()
        for filename in ('composer.json', 'composer.lock'):
            (original / filename).write_bytes(committed(rev, filename))
        classmap = [s['path'] for s in expected['source_files'] if s['path'].endswith('.php')
            and s['kind'] in {'owner', 'technical', 'contract'} and not s['path'].startswith(('bootstrap/', 'config/'))]
        recipe = {'runtime': runtime, 'revision': rev,
            'lock': (original / 'composer.lock').relative_to(ROOT).as_posix(),
            'composer_json': (original / 'composer.json').relative_to(ROOT).as_posix(),
            'roots': expected['package_roots'], 'satisfiers': expected['satisfiers'], 'autoload': {'classmap': classmap},
            'suffix': digest(canonical({'runtime': runtime, 'revision': rev, 'spec': build_projection('source', expected)}))[:32]}
        write_json(original / 'input.json', recipe)
        plan = _replay_projection('plan', original / 'input.json', plan_root, work, [original])
        selected = {p['name']: p for p in plan['packages']}
        require(set(packages) == set(selected), 'Fresh Composer package closure differs')
        require(packages_doc.get('edges') == plan['edges'], 'Fresh Composer dependency edges differ')
        for filename in ('composer.json', 'composer.lock'):
            require((root / filename).read_bytes() == (plan_root / filename).read_bytes(), 'Fresh projected ' + filename + ' differs')
            shutil.copyfile(plan_root / filename, fresh / filename)
        for path, data in source_bytes.items():
            target = fresh / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
        package_catalog = {p['composer_name']: p for p in manifests['packages']['packages'] if p['availability'] == 'installed'}
        readonly = [fresh / path for path in source_bytes] + [fresh / 'composer.json', fresh / 'composer.lock', plan_root]
        for name, record in selected.items():
            require(runtime in package_catalog[name]['consumer_profiles'], 'Package not admitted for runtime: ' + name)
            pin = manifests['artifacts']['package_inputs']['packages'][name]
            require(packages[name]['record_sha256'] == digest(canonical(record))
                and {key: packages[name][key] for key in ('record_sha256', 'tree_sha256')} == pin,
                'Committed package provenance differs: ' + name)
            package_root = local(root / 'vendor' / name)
            require(tree_sha256(package_root) == pin['tree_sha256'], 'Committed package bytes differ: ' + name)
            require(file_inventory(package_root) == packages[name]['files'], 'Package file inventory differs: ' + name)
            destination = fresh / 'vendor' / name
            shutil.copytree(package_root, destination)
            require(tree_sha256(destination) == pin['tree_sha256'], 'Copied immutable package bytes differ: ' + name)
            readonly.append(destination)
        # Composer scans files only; fresh locked bytes are mounted RO. No candidate generated PHP is loaded.
        immutable_files = file_inventory(fresh)
        tooling = _replay_projection('finalize', plan_root / 'projection.json', fresh, work, readonly)
        require(receipt['toolchain'] == tooling, 'Fresh Composer toolchain differs')
        generated = lambda inv: {p: h for p, h in inv.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')}
        fresh_inventory = file_inventory(fresh)
        require(all(fresh_inventory.get(path) == value for path, value in immutable_files.items()),
                'Immutable Composer input changed during replay')
        fresh_generated = generated(fresh_inventory)
        require(generated(inventory) == fresh_generated, 'Fresh Composer generated bytes differ')
        # Inspection loads only trusted freshly generated metadata, after the raw equality check.
        inspection = _replay_projection('inspect', original / 'input.json', fresh, work, [fresh, original])
        checked = _verify_build_integrity(root, None, php, _candidate=schema == 0, _inspection=inspection)
        require(checked[1] == inventory and (root / 'artifact.json').read_bytes() == receipt_bytes,
                'Build changed during provenance replay')
        final_inventory = file_inventory(root)
        final_inventory.pop('artifact.json')
        require(final_inventory == inventory, 'Build changed during provenance replay')
        data = canonical({'revision': rev, 'runtime': runtime, 'allowed_processes': roles,
            'source_manifest_sha256': receipt['source_sha256'], 'root_lock_sha256': receipt['root_lock_sha256'],
            'projected_lock_sha256': receipt['projected_lock_sha256'], 'projected_root_sha256': inventory['composer.json'],
            'packages_sha256': receipt['packages_sha256'], 'edges_sha256': digest(canonical(plan['edges'])),
            'autoload_sha256': digest(canonical(fresh_generated)), 'toolchain_sha256': digest(canonical(tooling)),
            'process_composition_sha256': receipt['process_composition_sha256'],
            'classmap_sha256': digest(canonical(inspection['classmap'])), 'inventory_sha256': digest(canonical(inventory)),
            'artifact_sha256': digest(receipt_bytes)})
        subject = MappingProxyType({'root': root, 'data': data, 'classmap': canonical(inspection['classmap']),
            'inventory': canonical(inventory), 'allowed_processes': canonical(roles), 'epoch': _BUILD_SUBJECT_EPOCH})
        _BUILD_SUBJECTS[id(subject)] = subject
        return subject
    finally:
        shutil.rmtree(work)


def assert_current_build_subject(subject, *, php='target'):
    require(_BUILD_SUBJECTS.get(id(subject)) is subject and subject['epoch'] is _BUILD_SUBJECT_EPOCH,
            'Foreign or stale build subject')
    current = verified_build_subject(subject['root'], php=php)
    require(current['data'] == subject['data'] and current['classmap'] == subject['classmap']
        and current['inventory'] == subject['inventory'] and current['allowed_processes'] == subject['allowed_processes'],
        'Current build subject differs')
    return current
