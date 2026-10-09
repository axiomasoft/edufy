#!/usr/bin/env python3
import importlib.util
s=importlib.util.spec_from_file_location('native','scripts/hybrid/build-native-authority.py')
b=importlib.util.module_from_spec(s);s.loader.exec_module(b)
b.ART=b.PLAN/'artifacts/A2/root-native-build-resume'
code=b.build('native-first-root-resume','cli-candidate','none')
b.save(b.ART/'native-first-root-resume/result.json',{'exit_code':code,'scope':'actual root-session native build; output joins/independent acceptance pending'})
raise SystemExit(code)
