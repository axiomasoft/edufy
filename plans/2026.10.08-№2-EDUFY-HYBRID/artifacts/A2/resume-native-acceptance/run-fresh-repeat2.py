#!/usr/bin/env python3
import hashlib, importlib.util, json
from pathlib import Path
ROOT=Path('/home/vostrikov/projects/edufy')
assert Path.cwd()==ROOT
path=ROOT/'scripts/hybrid/build-native-authority.py'
spec=importlib.util.spec_from_file_location('native',path)
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
m.ART=m.PLAN/'artifacts/A2/resume-native'
m.save(m.ART/'fresh-repeat2-dispatch.json', {'helper_sha256':m.sha(m.read(path)), 'schema_sha256':m.sha(m.read(ROOT/'scripts/hybrid/native-build-record.schema.json')), 'native_helper_sha256':m.NATIVE_HELPER_SHA, 'context':m.context(),'fresh_builder':m.REPEAT_BUILDER})
raise SystemExit(m.fresh_repeat())
