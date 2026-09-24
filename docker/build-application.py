#!/usr/bin/env python3
"""Build from Git objects, never live package checkouts or the caller's .env."""
import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import re
import subprocess
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parent.parent
# Build inputs only; runtime caches, secrets, uploads, vendor and tooling are absent.
INPUTS = ['app', 'Modules', 'bootstrap/app.php', 'bootstrap/providers.php', 'config',
          'database/migrations', 'database/seeders', 'routes',
          'resources', 'public/index.php', 'public/favicon.ico', 'public/robots.txt',
          'artisan', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
          '.dockerignore', 'vite.config.js', 'docs/03_Dev/design/19_MODULE_MAP.md', 'docker/php', 'docker/nginx', 'docker/application-sources.json', 'docker/build-application.py', 'compose.prod.yaml']


def git(repo, *args, env=None):
    return subprocess.check_output(['git', '-C', str(repo), *args], env=env)


def snapshot():
    """A retained local build commit; does not change HEAD, index or worktree."""
    with tempfile.TemporaryDirectory(prefix='edufy-index-') as tmp:
        env = dict(os.environ, GIT_INDEX_FILE=tmp + '/index')
        git(ROOT, 'read-tree', '--empty', env=env)
        git(ROOT, 'add', '--', *INPUTS, env=env)
        tree = git(ROOT, 'write-tree', env=env).decode().strip()
        revision = git(ROOT, 'commit-tree', tree, '-p', 'HEAD', '-m',
                       'build: immutable local application snapshot', env=env).decode().strip()
        git(ROOT, 'update-ref', 'refs/edufy/image-snapshots/' + revision, revision)
        return revision


def export(repo, revision, paths, destination):
    if not re.fullmatch(r'[0-9a-f]{40}', revision):
        raise ValueError('A full immutable Git commit is required')
    git(repo, 'cat-file', '-e', revision + '^{commit}')
    archive = git(repo, 'archive', '--format=tar', revision, *paths)
    with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
        tar.extractall(destination, filter='data')
    return hashlib.sha256(archive).hexdigest()


def build(revision, tag, prepare_only=False):
    if not re.fullmatch(r'[^\s@]+:[A-Za-z0-9_][A-Za-z0-9_.-]*', tag) or tag.endswith(':latest'):
        raise ValueError('Use an explicit non-latest image tag')
    with tempfile.TemporaryDirectory(prefix='edufy-image-') as tmp:
        source = Path(tmp) / 'source'
        private = Path(tmp) / 'private'
        export(ROOT, revision, INPUTS, source)
        manifest = (source / 'docker/application-sources.json').read_bytes()
        locked = {p['name']: p for p in json.loads((source / 'composer.lock').read_text())['packages']}
        for package in json.loads(manifest)['packages']:
            name = package['repository']
            repo = Path(os.environ.get(name.upper() + '_PATH', str(ROOT.parent / 'packages' / name)))
            actual = export(repo, package['revision'], [package['path']], private / name)
            if actual != package['archive_sha256']:
                raise ValueError('Private archive digest mismatch: ' + package['name'])
            record = locked[package['name']]
            if record['dist'] != dict(type='path', url='/opt/' + name + '/' + package['path'], reference=package['lock_reference']):
                raise ValueError('Private lock reference mismatch: ' + package['name'])
            metadata = json.loads((private / name / package['path'] / 'composer.json').read_text())
            for key in ['name', 'require', 'autoload', 'extra']:
                if metadata.get(key, {}) != record.get(key, {}):
                    raise ValueError('Private package metadata differs from lock: ' + package['name'] + ' ' + key)
        provenance = hashlib.sha256(manifest + (source / 'composer.lock').read_bytes()
                                    + (source / 'package-lock.json').read_bytes()).hexdigest()
        if not prepare_only:
            subprocess.run(['docker', 'build', '--target', 'application', '--build-context',
                            'private_sources=' + str(private), '--build-arg', 'APP_REVISION=' + revision,
                            '--build-arg', 'DEPENDENCY_PROVENANCE=' + provenance,
                            '-t', tag, '-f', str(source / 'docker/php/Dockerfile'), str(source)], check=True)
        print(json.dumps(dict(revision=revision, tag=tag, dependency_provenance=provenance)), flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--revision', help='Full Git commit, including build inputs')
    parser.add_argument('--snapshot', action='store_true', help='Retain a local build commit of current inputs')
    parser.add_argument('--tag', help='Explicit image tag (defaults to the revision)')
    parser.add_argument('--prepare-only', action='store_true')
    args = parser.parse_args()
    if bool(args.revision) == args.snapshot:
        parser.error('Select exactly one of --revision or --snapshot')
    try:
        revision = snapshot() if args.snapshot else args.revision
        build(revision, args.tag or 'edufy/app:' + revision, args.prepare_only)
    except (ValueError, subprocess.CalledProcessError) as error:
        parser.exit(1, str(error) + '\n')
