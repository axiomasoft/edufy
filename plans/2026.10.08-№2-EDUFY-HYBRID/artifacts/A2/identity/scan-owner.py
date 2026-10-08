from pathlib import Path
import json,sys,hashlib,collections
ROOT=Path(__file__).resolve().parents[5];sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php;import importlib.util
spec=importlib.util.spec_from_file_location('identity_source_coverage',ROOT/'scripts/hybrid/source-coverage.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module);scanner_identity=module.scanner_identity
out=Path(__file__).resolve().parent
paths=sorted(p.relative_to(ROOT).as_posix() for p in (ROOT/'Modules/Identity').rglob('*.php') if 'tests' not in p.relative_to(ROOT/'Modules/Identity').parts)
paths+=['vendor/axioma-studio/azguard-core/src/AzGuardServiceProvider.php','vendor/axioma-studio/azguard-context/src/AzGuardContextServiceProvider.php']
request=out/'scan-request.json';request.write_text(json.dumps({'root':'/app','paths':paths}))
r=target_php([str(ROOT/'scripts/hybrid/source-scan.php'),'--input',str(request)],out);(out/'scan.log').write_text(r.stderr)
if r.returncode:print(r.stderr);raise SystemExit(r.returncode)
data=json.loads(r.stdout);(out/'source-sites.json').write_text(json.dumps({'scanner':scanner_identity(),**data},ensure_ascii=False,indent=2)+'\n')
classifications={};unknown=[];stages=collections.Counter()
nonloading={'import_only':'syntactic_import','namespace_marker':'syntactic_namespace','class_string_literal':'syntactic_class_literal','declaration_class_string_literal':'syntactic_class_literal','event_name_literal':'symbolic_event_name'}
for id,site in data['sites'].items():
 kind=site['token_kind'];symbol=site['enclosing_symbol'];stage='declaration' if kind in {'inheritance','trait','attribute','type'} or kind.startswith('declaration_') else 'boot' if symbol=='<file>' or symbol.endswith(('::register','::boot')) or ('::register::<closure@' in symbol or '::boot::<closure@' in symbol) else 'active_resolution'
 c={'load_stage':stage,'status':'pending_semantic_classification'}
 if kind in nonloading:c.update(resolution='nonloading',nonloading_reason=nonloading[kind])
 elif site['resolved_target'] is None:c.update(resolution='unresolved_dynamic',reason='Finite target proof required; never inert/accepted');unknown.append(id)
 else:c.update(resolution='pending_authoritative_classmap_or_internal_symbols',target=site['resolved_target'])
 classifications[id]=c;stages[stage]+=1
ledger={'status':'pending','scope':'Every shipped Identity PHP plus actual AzGuard provider files; package/runtime full-source classification remains common integration','scanner':scanner_identity(),'php_files':data['php_files'],'sites':data['sites'],'classifications':classifications,'unresolved_site_ids':unknown,'load_stages':dict(stages),'common_harness':'container/callback source admission unsupported; owner probes do not accept source edges'}
(out/'source-closure-pending.json').write_text(json.dumps(ledger,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'status':'pending','files':len(data['php_files']),'sites':len(data['sites']),'unknown':len(unknown),'parse_errors':[p for p,f in data['php_files'].items() if f['parse_status']!='parsed'],'load_stages':dict(stages)}))
