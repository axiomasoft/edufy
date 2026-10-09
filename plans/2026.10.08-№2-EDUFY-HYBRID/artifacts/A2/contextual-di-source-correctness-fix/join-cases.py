#!/usr/bin/env python3
"""Pure AST fixture for mixed-case relay/bridge symbol joins; no runtime authority."""
import importlib.util,json,sys
from pathlib import Path
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
spec=importlib.util.spec_from_file_location('join_fixture_tests',ROOT/'scripts/hybrid/test-source-di.py');t=importlib.util.module_from_spec(spec);sys.modules[spec.name]=t;spec.loader.exec_module(t)
c=t.c;c.target_php=t.record_target
root=ROOT/'storage/hybrid/contextual-di-source-correctness-fix-20261009/case-joins';root.mkdir(exist_ok=True)
guards=['assertDIIntegrity','resolve','build','call','resolveDependencies','getContextualConcrete','findInContextualBindings','when','addContextualBinding','whenHasAttribute','afterResolvingAttribute','resolveFromAttribute','fireAfterResolvingAttributeCallbacks','resolveConcreteFromAttributes']
body='''<?php namespace illuminate\\container;
class Container {
 function SINGLETON() { $this->BIND(); }
 function SCOPED() { $this->SiNgLeToN(); }
 function GETCLOSURE() {}
 function CALL($app) { return bOUNDmETHOD::CaLl($app); }
 function RESOLVE($concrete) { return $this->BuIlD($concrete); }
}
namespace app\\runtime;
class RuntimeApplication {
'''+''.join(' function '+name.upper()+'() {}\n' for name in guards)+'''function register() { $this->SiNgLeToN('fixture', Example::class); }
}
'''
(root/'fixture.php').write_text(body)
a,_,_=c._analysis(root,php='target',scratch=root.parent,_include_native=True)
bridges=list(a['di']['guard_bridges'].values());registrations=[row for row in a['di']['registrations'].values() if row['enclosing_symbol']=='app\\runtime\\RuntimeApplication::register']
assert len(bridges)==2
assert {r['callee']['symbol'] for r in bridges}=={'illuminate\\container\\Container::CALL','illuminate\\container\\Container::RESOLVE'}
assert len(registrations)==1 and registrations[0]['api']=='singleton'
assert [r['symbol'] for r in registrations[0]['relay_sites']]==['illuminate\\container\\Container::SINGLETON','illuminate\\container\\Container::GETCLOSURE']
assert all(len(b['guard_descriptors'])==14 and b['entry']['symbol'].startswith('app\\runtime\\RuntimeApplication::') for b in bridges)
(OUT/'case-join-results.json').write_text(json.dumps({'outcome':'PASS pure AST case identity joins; synthetic fixture never product/runtime admission','analysis':a,'checks':['two mixed-class/method case bridges','all14 literal guard descriptor joins','singleton to BIND relay join','GETCLOSURE method index join','literal descriptor symbols/member spellings retained']},indent=2)+'\n')
print(json.dumps({'bridges':len(bridges),'guards':len(bridges[0]['guard_descriptors']),'relays':len(registrations[0]['relay_sites']),'outcome':'PASS'}))
