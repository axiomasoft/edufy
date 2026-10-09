#!/usr/bin/env python3
import importlib.util
spec=importlib.util.spec_from_file_location('builder','scripts/hybrid/build-native-authority.py')
b=importlib.util.module_from_spec(spec)
spec.loader.exec_module(b)
b.ART=b.PLAN/'artifacts/A2/native-sourcefree-build-final'
b.verify_builder('offline-probe-owned')
code=b.build('offline-cache-probe','acquisition','none')
b.save(b.ART/'offline-cache-probe/result.json',{'exit_code':code,'native_compile_performed':False,'scope':'actual acquisition-only offline cache experiment'})
raise SystemExit(code)
