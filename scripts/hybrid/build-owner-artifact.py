#!/usr/bin/env python3
"""Prepare a closed owner tree using the pinned target PHP/Composer toolchain."""
import importlib.util
from pathlib import Path
import sys

path = Path(__file__).with_name('artifacts.py')
spec = importlib.util.spec_from_file_location('owner_artifacts', path)
artifacts = importlib.util.module_from_spec(spec)
spec.loader.exec_module(artifacts)

if __name__ == '__main__':
    # Shared implementation and CLI; this entrypoint fixes the target toolchain.
    sys.argv = [sys.argv[0], 'prepare', *sys.argv[1:], '--php', 'target']
    try:
        artifacts.main()
    except (ValueError, KeyError, OSError) as error:
        print(error, file=sys.stderr)
        sys.exit(1)
