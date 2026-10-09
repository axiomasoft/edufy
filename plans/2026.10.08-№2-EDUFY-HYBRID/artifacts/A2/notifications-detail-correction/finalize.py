from pathlib import Path
import json,hashlib,re
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent;DETAIL=OUT.parents[2]/'execution/A2-notifications-detail.md'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
read=lambda n:json.loads((OUT/n).read_text())
methods=read('method-map.json')['methods'];pm=read('parameter-map.json');inventory=read('source-inventory.json');caps=read('capability-map.json')['capabilities'];target=read('target-receipt.json');assert target['exit_code']==0 and not (OUT/'target.stderr').read_text()
paths=sorted({m['source']['path'] for m in methods}|{s['source']['path'] for s in read('surface-map.json')['surfaces'] if s['id'].startswith('ND-S.migration.')}|{'Modules/Notifications/src/NotificationsServiceProvider.php','Modules/Notifications/src/Infrastructure/Channels/UnconfiguredChannelDriver.php'})
new=['Modules/Notifications/src/Infrastructure/Composition/NotificationsAdmission.php','Modules/Notifications/src/Infrastructure/Composition/NotificationsOperations.php']
envelope={'status':'independent_detail_recheck_required_no_source_lease','existing_owner_paths':[{'path':p,'sha256':sha(ROOT/p)} for p in paths],'prospective_new_owner_paths':new,'prospective_fragment':'architecture/composition/notifications.json','counts':{'existing':len(paths),'new':len(new),'fragment':1,'total':len(paths)+len(new)+1},'owned_now':['execution/A2-notifications-detail.md','artifacts/A2/notifications-detail-correction/**','storage/hybrid/notifications-detail-correction/**'],'never_in_this_lease':['product source','common exports','Kernel','bootstrap','composer','aggregate manifests','compiler','artifacts.py','other owner source','commit','push'],'records_semantics':'ND-M/ND-D/nd.operation/nd.admission IDs are exact LOCAL AUDIT joins, NOT a fabricated composition record kind, actual framework registration or new common API. Fragment may describe only actual owner binding/provider/command/schedule/migration/lifecycle/config/handler sites under existing schema, with existing A1 IDs. Held event consumer never marked registered. Metadata-only notifications.files has no runtime operation.', 'dependencies':[{'id':'ND-H1','owner':'root/B1','requirement':'Reviewed owner-local consumer registration and event document loader; no such existing API found. events-registry JSON and direct handle are not registration.'},{'id':'ND-H2','owner':'root/A3','requirement':'Framework migrate admission before DatabaseManager/migrator repository connection, distinct from direct owner migration bodies.'},{'id':'ND-H3','owner':'root/source-v3/native-launch','requirement':'Accepted process-bound native startup, source index/AST harness and fresh closed Composer owner projection; do not borrow tooling context as process startup authority.'},{'id':'ND-H4','owner':'B5','requirement':'Existing unsupported club audience for clubs.sessions.materialized, real external drivers and unknown external send outcomes remain explicit gaps.'}],'source_write_grant':'none; root may issue exact prospective source paths only after separate independent ND-D1 material recheck','source_rules':{'factory_paths':'Both shipped factories excluded from production final tree and Composer classmap; current owner45 includes them as source inventory, exclusion does not delete files. Production model newFactory references are test-only and must be source-classified rather than exported as foreign roots.','lazy_helper':'NotificationsAdmission::require(string $capability): void delegates only to app(App\\Runtime\\CompositionManifest::class)->requireCapability($capability). Proposed resolve(object|false|null $dependency,string $realType): object uses supplied object unchanged; null/false resolve app($realType), then assert instance of exact real type. Call resolve only AFTER exact operation or pending branch admission, without readonly property assignment. No closures/ports/interface inventions.','defaults':'Exact22 map in NotificationsOperations; install global beforeResolving callback before typed callbacks. Use normalized string key; no is_subclass_of/class_exists/Reflection for membership check. Keep seven original bindings/lifetimes. Default Notify/bus/transfer/scanner/digest/listener make deny; direct build/new may construct inert union defaults and deny at first method.','command_envelope':'Real command class + original signature/options, actual BoundMethod union parameter; require before app dependency/now/option/info. CapabilityUnavailable propagates to ordinary framework error/nonzero exit; SUCCESS and Prepared/Relayed output unreachable while pending. Scheduler uses real command, no UnavailableCommand.','migrations':'Entry require notifications.migrations.execute in all12 shipped bodies before model/Schema/DDL/foreign FK/lifecycle/catalog work. Preserve DDL/CHECK/triggers/history. Direct guards do not satisfy framework preconnection requirement.','erasure':'Require lifecycle.erase outside callbacks/catches before first NotificationPreference delete at line21. Registry admission alone is too late.','scanner':'Require categories.synchronize before ModuleCatalog::modules and is_subclass_of at line19 for all11 concrete producer helpers; pure exported CategoryRegistrar does not grant loading helper implementations.','catch':'In Notify::relayCurrentTenant and DigestJob::deliverForCurrentTenant catch(Throwable), immediately rethrow actual App\\Runtime\\CapabilityUnavailable before retry/update/log/continued success; retain ordinary exception behavior.','preserve_business':'117 named scenarios +48 local/alternate cases; local category/preferences/detector SQL remains real query-bearing behavior, declarations/casts/windows/jitter/metadata/InApp stay local; no false successes/fake rows/blanket namespace guards.','roles':'HTTP/worker no commands/schedule/migrations; console real2commands + migrations, no schedules; scheduler real2commands+2 everyMinute withoutOverlapping schedules, no migrations. DigestJob remains local readonly service, no Queue carrier or HTTP routes invented.'}}
(OUT/'implementation-envelope.json').write_text(json.dumps(envelope,ensure_ascii=False,indent=2)+'\n')
# readable exact signatures accompany machine-readable argument row maps
lines=['# ND-D1 exact constructor and command rewrites','', 'Current source45 PHP; proposed signatures only. Each alias resolves to the exact existing FQN in parameter-map.json. Keep original visibility/readonly promotion, argument order and names. Constructors perform no resolution/admission/effect; method and branch checks govern execution. Notify drivers remains an array and gains the exact default `[]`.','']
for sig in pm['signatures']:
 lines+=['## '+sig['class']+'::'+sig['method'],'','Source `'+sig['source']['path']+':'+str(sig['source']['line'])+'`, SHA256 `'+sig['source']['sha256']+'`.','','```php',sig['planned_signature'],'```','','| Argument | Existing declaration | Planned declaration | Admission and first invocation |','| --- | --- | --- | --- |']
 for r in sig['fixture_parameters']:
  lines+=['| `'+r['name']+'` | `'+r['existing_declaration'].replace('|','\\|')+'` | `'+r['planned_declaration'].replace('|','\\|')+'` | `'+r['method_capability']+'`, `'+r['first_invocation']+'`; dependency default `'+str(r['dependency_default_capability'])+'` |']
 lines+=['']
(OUT/'parameter-table.md').write_text('\n'.join(lines)+'\n')
text=DETAIL.read_text().split('\n\n## ND-D1 exact correction and independent recheck envelope')[0]
text=text.replace('2026-10-09. **Detail ready; no production implementation grant.** Current lease\nis this document, `artifacts/A2/notifications-detail/**`, and ignored scratch\n`storage/hybrid/notifications-detail/**`.', '2026-10-09. **ND-D1 corrected detail ready for separate independent recheck;\nno production implementation grant.** Current correction lease is this document,\n`artifacts/A2/notifications-detail-correction/**`, and ignored scratch\n`storage/hybrid/notifications-detail-correction/**`. Prior detail/review snapshots\nand RED/framework prototypes remain unchanged.')
text=text.replace('`capture.py` records **51 Notifications PHP files**:42 src,8 database (six\nmigrations/two factories),one event-routing resource.', '`notifications-detail-correction/source-inventory.json` records **45 current\nNotifications PHP files**:36 src,8 database (six migrations/two factories),one\nevent-routing resource. Historical `capture.py` recorded 51 before six exact\ndeclarations moved; that snapshot is retained.')
text=text.replace('## Exact common declaration requests — root only','## Accepted exact common declarations — root integration retained')
text=text.replace('Root may move only after separate peer review.', 'Root already moved the exact seven declarations after separate peer review;\nsee fifth-batch/exact-common-extraction.json and the independent common-extraction\nreceipt. contracts23/Kernel49 are current, all seven wire_ready=false.')
text=text.replace('Second distinct request: scalar-only', 'The second accepted exact move is scalar-only')
text=text.replace('This is an additional root/School owner review request,', 'This was a distinct root/School owner review request,')
text=text.replace('Independent review request: challenge exact six export purity/closure/all\nconsumers and separate TransferNotifier declaration gap;', 'Historical initial independent review request (Common decision now accepted):\nchallenge exact six export purity/closure/all consumers and separate\nTransferNotifier declaration gap;')
# Make older executed-check paragraph explicitly historical instead of contradictory.
text=text.replace('Actually executed: cwd/Git root/read-only targeted inspections;', 'Historical original author checks (not repeated by correction):\ncwd/Git root/read-only targeted inspections;')
text+='''

## ND-D1 exact correction and independent recheck envelope

The review's 14-case counterexample remains unchanged. `?RealType $arg = null`
is not the correction: Container/BoundMethod may resolve it before the body
when bound/contextual. All **47 actual arguments** across **14 constructors
and two command handles** are now listed with old type/name/default, exact
real FQN, new union/default, argument order, admission and first invocation in
[parameter-table.md](../artifacts/A2/notifications-detail-correction/parameter-table.md)
and [parameter-map.json](../artifacts/A2/notifications-detail-correction/parameter-map.json).
Use `RealType|false|null $sameName = null` for each collaborator, including
previous nullable collaborators; use `array $drivers = []` for Notify. Original
named real collaborator injection and supplied driver maps retain identity.
The real type is retained; `false` and `null` only represent lazy defaults.
There are no new interfaces or renamed collaborator arguments.

Constructors remain inert. After the exact method/branch admission, use the
supplied collaborator if present, otherwise resolve its exact real type through
the existing container, in the original business order. Keep readonly properties
unchanged; use local resolved variables or local accessors. Do not resolve every
argument eagerly at method entry. In particular, allowlist false/crisis-InApp,
seven potentialParentIds empty branches, retention metadata, and already
attested producer.module need no pending foreign collaborator. Non-attested
module() must reach ModuleIdentity admission before catalog lookup. Caller denial
in forEvent stays ahead of event admission; nested eventOwner restoration stays
in finally. NotificationProducer is optional in the old source but still eager
if bound as a NamedType; its new union follows the same rule.

The finite maps are joined by stable local audit record IDs:

- [capability-map.json](../artifacts/A2/notifications-detail-correction/capability-map.json):
  all30 exact unavailable capability/owner/reason envelopes, with executable
  case/default/method/surface joins. notifications.files is metadata only.
- [default-map.json](../artifacts/A2/notifications-detail-correction/default-map.json):
  all22 exact abstract/concrete/foreign defaults, with exact/alias/contextual
  make cases, parameter joins and local operation/admission IDs.
- [method-map.json](../artifacts/A2/notifications-detail-correction/method-map.json):
  all24 public seams with current source SHA/line/range, exact first effect,
  concrete named valid input fixtures, method capability, A1 IDs and case IDs.
- [case-map.json](../artifacts/A2/notifications-detail-correction/case-map.json):
  186 finite required cases for direct new, build bound/contextual, supplied
  collaborators, BoundMethod named inputs, default targets and both genuine
  registered/scheduled commands. Each has an exact named unavailable envelope
  and an earliest-effect trap. These are required future owner tests, not
  claimed execution receipts.
- [surface-map.json](../artifacts/A2/notifications-detail-correction/surface-map.json):
  12 actual migration bodies, three external drivers, two exact production
  factory exclusions, and one separately HELD framework migrate case.
- [branch-map.json](../artifacts/A2/notifications-detail-correction/branch-map.json):
  48 local/alternate scenarios, including all11 concrete producer helpers,
  catches, initial erasure delete, metadata/InApp and real local query traps.
- [preservation-map.json](../artifacts/A2/notifications-detail-correction/preservation-map.json):
  117 additional named validation, recipient/context, routing, preference/cast,
  digest, durable delivery, retry/visibility, retention and erasure scenarios.
  Query-bearing success requires future isolated PostgreSQL acceptance; this
  no-DB detail never substitutes successful ORM rows.

`nd.operation.*`/`nd.admission.*`/ND record IDs are explicit **local audit joins**,
not invented composition record kinds or framework registrations. Actual
fragment registration IDs must correspond only to the real seven bindings,
provider, commands, schedules, lifecycle declarations, migration path and local
resource sites under the existing schema/A1 attribution. No held event-consumer
record is reported installed. HTTP and queued-job surfaces are explicitly absent;
DigestJob::run is a direct local service call. Event direct-handle cases do not
prove delivery through the dispatcher. The unsupported club audience stays B5.

Default resolution has a global exact string-key gate before Laravel's typed
beforeResolving is_subclass_of loop. Normalize aliases using the actual container
alias map; no namespace scan/class_exists/Reflection membership check. build/new
bypass that hook, so lazy unions plus first method checks are required. Bus factory
checks delivery.send before constructing drivers or resolving collaborators;
transfer default checks delivery.transfer and its body checks again before the
injected container's bus make. The finite default map also gives SettingsPort
its general settings.resolve gate, while recipient/crisis/channel method seams
retain their more specific capabilities. Do not blanket-guard local CategoryRegistry
or PreferenceResolver: their SQL/query semantics remain active.

Scanner admission precedes ModuleCatalog::modules and RegisterModuleCategories
line19 is_subclass_of for all11 actual helpers; exact current helper byte hashes
and historical A1 attribution are retained in branch-map. Erasure admission is
outside catches/callbacks before line21 initial preference delete. Both broad
catch alternatives rethrow the same CapabilityUnavailable before retry/update/log/
continued success. Owner up/down guards deny before models/FKs/Schema/DDL; framework
connection creation is a distinct held root requirement. Keep migrations' CHECKs,
two trigger functions/triggers and rollback history guards; do not redesign FKs
or make foreign model factories a namespace exemption.

The task ran the existing target_php helper read-only. Its effective Compose
configuration was checked before every probe: pinned PHP image, only tooling
service, network none, root filesystem read-only, no DB/ports, bounded task/helper
invocation bind mounts, /tmp tmpfs. Owned compose down exited0. The final exact
real-type prototypes passed **118 cases, PHP8.5.8, exit0**: 48 unbound/bound/contextual
build/BoundMethod defaults, four named real injection cases, and 66 exact/alias/
actual contextual default-gate cases using the existing CompositionManifest and
CapabilityUnavailable envelope. Collaborator factory effects and foreign
collaborator autoload attempts were0. Laravel support class loads are recorded
separately. Prototypes retain real type names and original argument order; fixture
properties are public for observation and do not claim rewritten owner bodies.
No owner provider, application boot, product SQL, network or shell scanner ran.

Final argv, per-subprocess exits, effective mounts, helper/runner SHA256 and
all118 results are in
[target-receipt.json](../artifacts/A2/notifications-detail-correction/target-receipt.json).
The original14 negative cases were read, not rerun. Correction attempt1 rejected
its overly broad autoload counter (exit255); attempt2 had invalid regex warnings
and is unaccepted despite exit0; attempt3 counted first-load CapabilityUnavailable
as an effect (exit255). Their source/output/receipts are preserved as attempt-1/2/3
artifacts. The final counter distinguishes framework loads by exact namespace,
preloads the legitimate App exception and has no stderr/warnings. A subsequent
material change made the default contextual case a real typed-host build before
its contextual factory; final118 receipt is that stronger case set.

[implementation-envelope.json](../artifacts/A2/notifications-detail-correction/implementation-envelope.json)
contains exact prospective existing/new owner paths and initial hashes, local
helper signatures, role rules and named held dependencies. A fresh independent
reviewer must re-read actual source/argument tables and challenge this finite map,
including current45 source, accepted contracts23/Kernel49, drivers=[], named injection,
first scan/erasure effects, catches and preserved local branches. Root may issue
an exact source lease only after that separate material recheck. Common consumer/event
loader, framework migrate preconnection and accepted native process/source harness
remain root dependencies; no unreviewed common API or source-ready flag is fabricated.
A2/all15 whole-source gates and B5 remain pending.
'''
DETAIL.write_text(text)
print(json.dumps({'detail':str(DETAIL.relative_to(ROOT)),'implementation_envelope_paths':envelope['counts'],'prototype_cases':target['result']['case_count']}))
