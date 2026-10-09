#!/usr/bin/env python3
import importlib.util,sys
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy');assert Path.cwd()==ROOT
spec=importlib.util.spec_from_file_location('native',ROOT/'scripts/hybrid/build-native-authority.py')
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
label=sys.argv[1] if len(sys.argv)==2 else 'native-resume-20261009-attempt3'
m.native_probes(label)
