#!/usr/bin/env python3
"""Compile and seal one target process cache bundle, using only an explicit artifact."""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import uuid

from artifacts import local, target_php


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--artifact', required=True, type=Path)
    parser.add_argument('--process', required=True)
    parser.add_argument('--php', default='target', help='target uses the pinned isolated PHP image; an explicit executable is for compatible local tooling')
    args = parser.parse_args()
    root = local(args.artifact)
    receipt = json.loads((root / 'artifact.json').read_text())
    if args.process not in receipt['allowed_processes']:
        parser.error('Unknown process for this owner artifact')
    for value in [receipt['runtime'], args.process, receipt['revision'], receipt['process_composition_sha256'][args.process]]:
        if not re.fullmatch('[a-zA-Z0-9_]+', value):
            parser.error('Invalid identity component')
    generation = uuid.uuid4().hex
    identity_root = root / 'storage/runtimes' / receipt['runtime'] / args.process / receipt['revision'] / receipt['process_composition_sha256'][args.process]
    final_root = identity_root / 'bootstrap'
    if final_root.exists() or final_root.is_symlink():
        parser.error('A cache generation already exists; build a fresh artifact instead of clearing live caches')
    environment = dict(os.environ, APP_RUNTIME=receipt['runtime'], APP_PROCESS=args.process)
    hook = Path(__file__).with_name('composer-runtime-hook.php')
    results = []
    for operation in ['packages', 'config', 'routes', 'events', 'seal']:
        command = [str(hook), '--artifact=' + str(root), '--generation=' + generation, '--operation=' + operation]
        if args.php == 'target':
            completed = target_php(command, root, {'APP_RUNTIME': receipt['runtime'], 'APP_PROCESS': args.process})
        else:
            completed = subprocess.run([args.php, *command], env=environment, text=True, capture_output=True)
        if completed.returncode:
            print(completed.stderr, end='', file=__import__('sys').stderr)
            raise RuntimeError('Cache bundle not published; failed operation: ' + operation)
        results.append(json.loads(completed.stdout))
    staged = identity_root / ('build-' + generation) / 'bootstrap'
    identity = json.loads((staged / 'identity.json').read_text())
    if identity.get('sealed') is not True:
        raise RuntimeError('Unsealed cache bundle cannot be published')
    # Staging and final reside on the same filesystem. The whole directory moves.
    os.rename(staged, final_root)
    print(json.dumps({'runtime': receipt['runtime'], 'process': args.process, 'generation': generation,
                      'cache_root': str(final_root), 'operations': results}, sort_keys=True))


if __name__ == '__main__':
    main()
