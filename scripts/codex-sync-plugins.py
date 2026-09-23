#!/usr/bin/env python3
"""Synchronize the project's selected plugins through native Codex marketplace installation."""
import json
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[1]
config = json.loads((root / '.swissknife.json').read_text())
subprocess.run(['codex', 'plugin', 'marketplace', 'upgrade', 'swissknifeman', '--json'], check=True)
for plugin in config['plugins']:
    subprocess.run(['codex', 'plugin', 'add', f'{plugin}@swissknifeman', '--json'], check=True)
