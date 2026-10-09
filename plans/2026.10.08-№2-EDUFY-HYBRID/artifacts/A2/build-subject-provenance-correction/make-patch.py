from pathlib import Path
import difflib
ROOT=Path('/home/vostrikov/projects/edufy')
OUT=Path(__file__).resolve().parent

def proposed_source():
    source=(ROOT/'scripts/hybrid/artifacts.py').read_text()
    updated=source.replace('def verify(output, composer=None, php=None, *, _candidate=False, _closure=False):',
        'def _verify_build_integrity(output, composer=None, php=None, *, _candidate=False, _inspection=None):',1)
    old="    inspection = invoke_projection('inspect', output / 'artifact.json', output, composer or shutil.which('composer'), php or 'target')"
    assert updated.count(old)==1
    updated=updated.replace(old,"    inspection = _inspection if _inspection is not None else invoke_projection('inspect', output / 'artifact.json', output, composer or shutil.which('composer'), php or 'target')",1)
    anchor='    if not _candidate or _closure:\n'
    assert updated.count(anchor)==1
    updated=updated.replace(anchor,"    return receipt, inventory, composition, spec, packages, inspection\n\n\n"
        "def verify(output, composer=None, php=None, *, _candidate=False, _closure=False):\n"
        "    receipt, inventory, composition, spec, packages, inspection = _verify_build_integrity(\n"
        "        output, composer, php, _candidate=_candidate)\n"+anchor,1)
    anchor='\n\ndef promote(output, coverage_path, proof_inputs_path, composer=None, php=\'target\'):'
    assert updated.count(anchor)==1
    updated=updated.replace(anchor,'\n\n'+(OUT/'subject-extension.py').read_text()+anchor,1)
    updated=updated.replace('def target_php(command, writable_root, extra_env=None):',
        'def target_php(command, writable_root, extra_env=None, *, readonly_inputs=()):',1)
    anchor="    control = local('storage/hybrid/a2-tooling', exists=False)"
    addition="""    # Replay alone needs immutable source/package overlays inside its owned output.
    readonly = [local(path) for path in readonly_inputs]
    require(len(set(readonly)) == len(readonly), 'Duplicate readonly tooling input')
    for path in readonly:
        require(path != output and path.is_relative_to(output) and (path.is_file() or path.is_dir()),
                'Readonly tooling input must be regular and inside owned output')
        require(not any(path != other and (path.is_relative_to(other) or other.is_relative_to(path)) for other in readonly),
                'Overlapping readonly tooling inputs')
        if path.is_dir(): file_inventory(path)
"""
    assert updated.count(anchor)==1
    updated=updated.replace(anchor,addition+anchor,1)
    anchor="    write_json(invocation / 'compose.json', override)"
    addition="""    override['services']['tooling']['healthcheck'] = {'disable': True}
    override['services']['tooling']['volumes'].extend(
        {'type': 'bind', 'source': str(path), 'target': target_path(path), 'read_only': True} for path in readonly)
"""
    updated=updated.replace(anchor,addition+anchor,1)
    anchor="    for mount in service['volumes']:\n"
    addition="""    require(set(json.loads(config.stdout)['services']) == {'tooling'}, 'Unexpected tooling service')
    require({mount['source'] for mount in service['volumes'] if mount.get('read_only') and mount['source'] in {str(path) for path in readonly}}
            == {str(path) for path in readonly}, 'Readonly replay mounts differ')
"""
    updated=updated.replace(anchor,addition+anchor,1)
    updated=updated.replace("command = ['docker', 'compose', '-p', project", "command = ['docker', 'compose', '--env-file', '/dev/null', '-p', project",1)
    compile(updated,'<proposed-v2-memory>','exec')
    return source,updated

if __name__=='__main__':
    source,updated=proposed_source()
    (OUT/'artifacts.py.proposed.v2.patch').write_text(''.join(difflib.unified_diff(source.splitlines(keepends=True),updated.splitlines(keepends=True),
        fromfile='a/scripts/hybrid/artifacts.py',tofile='b/scripts/hybrid/artifacts.py')))
    print('Compiled proposed v2 in memory; common file unchanged')
