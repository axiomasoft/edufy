#!/usr/bin/env python3
import importlib.util
spec=importlib.util.spec_from_file_location('builder','scripts/hybrid/build-native-authority.py')
b=importlib.util.module_from_spec(spec)
spec.loader.exec_module(b)
b.ART=b.PLAN/'artifacts/A2/native-sourcefree-build-final/native-output'
code=b.build('native-first','cli-candidate','none')
b.save(b.ART/'native-first/result.json',{'exit_code':code,'scope':'actual native candidate build; output joins/review pending'})
raise SystemExit(code)
