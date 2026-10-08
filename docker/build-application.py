#!/usr/bin/env python3
"""Build one immutable owner image from a verified tree, never sibling sources."""
import argparse
import importlib.util
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parent.parent
spec = importlib.util.spec_from_file_location('owner_artifacts', ROOT / 'scripts/hybrid/artifacts.py')
artifacts = importlib.util.module_from_spec(spec)
spec.loader.exec_module(artifacts)


def build(artifact, tag, prepare_only=False):
    artifact = artifacts.local(artifact)
    receipt = artifacts.read_json(artifact / 'artifact.json')
    result = artifacts.verify(artifact)
    artifacts.require(':' in tag and not tag.endswith(':latest') and not any(c.isspace() for c in tag), 'Explicit non-latest image tag required')
    if not prepare_only:
        context = artifacts.local('storage/hybrid/image-contexts/' + result['artifact_sha256'], exists=False)
        context.mkdir(parents=True, exist_ok=True)
        for relative in ['docker/php/Dockerfile', 'docker/php/php.ini',
                         'docker/php/entrypoint.d/20-init-storage-permissions.sh', 'docker/nginx/default.conf']:
            target = context / relative
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(artifacts.committed(receipt['revision'], relative))
        subprocess.run(['docker', 'build', '--target', 'application', '--build-context',
                        'owner_artifact=' + str(artifact), '--build-arg', 'APP_REVISION=' + receipt['revision'],
                        '--build-arg', 'APP_RUNTIME=' + receipt['runtime'], '--build-arg',
                        'DEPENDENCY_PROVENANCE=' + receipt['packages_sha256'],
                        '-t', tag, '-f', str(context / 'docker/php/Dockerfile'), str(context)], check=True)
    print(artifacts.canonical(dict(result, tag=tag, image_built=not prepare_only)).decode())


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--artifact', required=True, help='In-project verified owner artifact directory')
    parser.add_argument('--tag', required=True)
    parser.add_argument('--prepare-only', action='store_true')
    args = parser.parse_args()
    try:
        build(args.artifact, args.tag, args.prepare_only)
    except (ValueError, KeyError, OSError, subprocess.CalledProcessError) as error:
        print(error, file=sys.stderr)
        sys.exit(1)
