#!/usr/bin/env python3
"""A2 source-free build contract and closed tree checks. Never starts a database."""
import argparse
import importlib.util
import io
import json
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import tarfile

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('owner_artifacts', ROOT / 'scripts/hybrid/artifacts.py')
artifacts = importlib.util.module_from_spec(spec)
spec.loader.exec_module(artifacts)


def docker_contract(text):
    stages = {}
    current = None
    for line in text.splitlines():
        if line.startswith('FROM '):
            match = re.fullmatch(r'FROM (\S+) AS (\S+)', line)
            assert match, 'Every stage must have an explicit name'
            parent, current = match.groups()
            stages[current] = {'parent': parent, 'lines': []}
        elif current:
            stages[current]['lines'].append(line)
    assert stages['application']['parent'] == 'runtime', 'Final image must inherit source-free basis'
    assert '@sha256:' in stages['runtime']['parent'], 'Shared basis must be pinned'
    final_copies = [line for line in stages['application']['lines'] if line.startswith('COPY ')]
    assert final_copies == ['COPY --chown=www-data:www-data --from=owner_artifact / /var/www/html/'], 'Final COPY must use closed artifact only'
    assert not any(re.search(r'\b(Modules|vendor|app|private_sources)\b', line) for line in stages['runtime']['lines'] if line.startswith(('COPY ', 'ADD '))), 'Shared basis contains application inputs'


def static_checks():
    text = (ROOT / 'docker/php/Dockerfile').read_text()
    docker_contract(text)
    failures = 0
    for mutant in [text.replace('FROM runtime AS application', 'FROM dependencies AS application'),
                   text.replace('--from=owner_artifact', '--from=dependencies'),
                   text.replace('WORKDIR /var/www/html', 'WORKDIR /var/www/html\nCOPY Modules Modules', 1)]:
        try:
            docker_contract(mutant)
        except AssertionError:
            failures += 1
    assert failures == 3, 'Source/layer negative accepted'
    composer = json.loads((ROOT / 'composer.json').read_text())
    assert not composer.get('repositories'), 'External source repository defaults remain'
    assert composer['extra']['laravel']['dont-discover'] == ['*']
    scripts = str(composer['scripts'])
    assert 'ComposerScripts' not in scripts and 'package:discover' not in scripts
    sources = json.loads((ROOT / 'docker/application-sources.json').read_text())
    assert sources['external_package_paths'] is False
    helper = (ROOT / 'docker/build-application.py').read_text()
    assert 'ROOT.parent' not in helper and 'private_sources' not in helper and '_PATH' not in helper
    return {'source_free_docker_contract': 'PASS', 'negative_mutants': failures, 'external_package_defaults': 'absent'}


def path_negatives():
    base = ROOT / 'storage/hybrid/artifact-tooling'
    base.mkdir(parents=True, exist_ok=True)
    count = 0
    for value in ['../outside', '/tmp/outside', 'storage/../composer.json']:
        try:
            artifacts.local(value, exists=False)
        except ValueError:
            count += 1
    with tempfile.TemporaryDirectory(prefix='paths-', dir=base) as directory:
        link = Path(directory) / 'source'
        link.symlink_to(ROOT / 'composer.json')
        try:
            artifacts.local(link)
        except ValueError:
            count += 1
    assert count == 4
    return {'input_escape_and_symlink_negatives': count}


def archive_negatives():
    base = ROOT / 'storage/hybrid/artifact-tooling'
    rejected = 0
    with tempfile.TemporaryDirectory(prefix='archives-', dir=base) as directory:
        root = Path(directory)
        for index, name in enumerate(['../outside.php', '/absolute.php', 'symlink.php']):
            stream = io.BytesIO()
            with tarfile.open(fileobj=stream, mode='w') as archive:
                info = tarfile.TarInfo(name)
                if index == 2:
                    info.type = tarfile.SYMTYPE
                    info.linkname = str(ROOT / 'composer.json')
                archive.addfile(info, io.BytesIO())
            data = stream.getvalue()
            (root / 'input.tar').write_bytes(data)
            receipt = {'archive': 'input.tar', 'archive_sha256': artifacts.digest(data),
                       'files': {name: artifacts.digest(b'')}, 'tree_sha256': ''}
            try:
                artifacts.unpack_package(root, receipt, root / ('out-' + str(index)))
            except ValueError:
                rejected += 1
    assert rejected == 3
    return {'archive_traversal_and_symlink_negatives': rejected}


def projection_graph_checks():
    """Use Composer's locked graph without loading application/package PHP."""
    php, composer = shutil.which('php'), shutil.which('composer')
    assert php and composer, 'Host metadata toolchain required for graph check'
    base = ROOT / 'storage/hybrid/artifact-tooling'
    rejected = 0
    with tempfile.TemporaryDirectory(prefix='graph-', dir=base) as directory:
        root = Path(directory)
        original = json.loads((ROOT / 'composer.lock').read_text())
        for case in ['positive', 'missing-branch-alias', 'missing-framework-replace']:
            output = root / case
            output.mkdir()
            lock = json.loads(json.dumps(original))
            for package in lock['packages']:
                if case == 'missing-branch-alias' and package['name'] == 'axioma-studio/azguard-core':
                    package['extra'].pop('branch-alias')
                if case == 'missing-framework-replace' and package['name'] == 'laravel/framework':
                    package.pop('replace')
            artifacts.write_json(output / 'input.lock', lock)
            request = {'runtime': 'school', 'lock': str(output / 'input.lock'), 'composer_json': str(ROOT / 'composer.json'),
                'roots': ['laravel/framework', 'axioma-studio/azguard-core', 'axioma-studio/azguard-context'],
                'satisfiers': {}, 'autoload': {'classmap': []}, 'suffix': 'closedgraphcheck'}
            artifacts.write_json(output / 'input.json', request)
            try:
                plan = artifacts.invoke_projection('plan', output / 'input.json', output, composer, php)
            except ValueError as error:
                assert case != 'positive' and 'Expected one locked satisfier' in str(error), error
                rejected += 1
                continue
            assert case == 'positive', 'Invalid dependency graph accepted'
            names = {package['name'] for package in plan['packages']}
            assert {'laravel/framework', 'axioma-studio/azguard-core', 'axioma-studio/azguard-context'} <= names
            assert 'laravel/tinker' not in names and 'axioma-studio/chatom' not in names
            assert not names & {package['name'] for package in original['packages-dev']}
            roots = json.loads((output / 'composer.json').read_text())
            assert 'scripts' not in roots and roots['repositories'] == {'packagist.org': False}
            assert roots['config']['allow-plugins'] is False
    assert rejected == 2
    return {'composer_locked_graph': 'PASS', 'alias_and_replace_negatives': rejected}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--artifact', help='Also verify an actual materialized owner artifact')
    args = parser.parse_args()
    result = dict(static_checks(), **path_negatives(), **archive_negatives(), **projection_graph_checks())
    if args.artifact:
        result['artifact'] = artifacts.verify(artifacts.local(args.artifact))
    print(json.dumps(result, ensure_ascii=False, sort_keys=True))
