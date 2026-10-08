#!/usr/bin/env python3
"""Owned command recorder; no acceptance/promotion path."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys

PROJECT = Path(__file__).resolve().parents[5]
EVIDENCE = Path(__file__).resolve().parent
label = sys.argv[1]
argv = sys.argv[2:]
result = subprocess.run(argv, cwd=PROJECT, text=True, capture_output=True)
log = EVIDENCE / (label + '.log')
log.write_text(result.stdout + result.stderr)
receipt = {'cwd': str(PROJECT), 'argv': argv, 'exit': result.returncode,
    'log': log.name, 'log_sha256': hashlib.sha256(log.read_bytes()).hexdigest()}
(EVIDENCE / (label + '-command.json')).write_text(json.dumps(receipt, indent=2) + '\n')
print(json.dumps(receipt))
print((result.stdout + result.stderr)[-2500:])
sys.exit(result.returncode)
