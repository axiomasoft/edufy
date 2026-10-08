# A2 Identity — фактический bounded owner результат

2026-10-08. Checkpoint `55c650f9110cbc75d474bbb4c342647145142b10`.
**Major build bypass исправлен и независимо перепроверен; source closure и весь A2 не приняты.**
Независимое implementation/security review выполнено другим агентом; финальная provenance проверка evidence index завершается.

## Изменения

- `Modules/Identity/src/Domain/Models/User.php`: удалены Chatable import,
  implements и три Chatom метода. Сохранены Authenticatable, credentials,
  hidden password/remember_token, casts, auth session/reset модели.
  `config/auth.php` фиксирует локальный User вместо dynamic AUTH_MODEL.
- Настоящий Identity provider использует kernel LifecycleRegistrar и сохраняет
  пять локальных erasure models. User settings callback отказывает при пустом
  id/school, а school operation проверяет named capability **до User query**.
  Identity migrations metadata регистрируется только console.
- `config/az-guard.php`: только реальные Admin/API панели, UUID и strict panels.
  После context package регистрации Identity boot восстанавливает собственный
  PermissionLayer. Этот слой сохраняет platform-account правило и не выдаёт
  school/gov grants; membership unavailability не становится пустым списком.
- `Identity\Contracts\AccountRetentionClock` и локальный reader заменяют
  foreign Platform implements. Legacy Platform abstraction **не зарегистрирован**
  в active fragment: его межсервисный consumer требует B2 public account port.
- Typed school membership/permission adapters возвращают exact named unavailable
  на каждом методе. Original school context/onboarding/privacy/school creation/
  account merge/audited school read имеют guarded interface и concrete factories,
  а публичные methods проверяют capability до query/callback/side effect.
- Consent reads остаются локальными. Explicit local factory создаёт consent
  service без AuditPort даже при существующем audit binding; grant/revoke gate
  предшествует query, audit разрешается только в write path. Constructor slots теперь optional interface|Closure|null: Container::build
  не autowire внешние ports. Typed getters вызываются только после operation
  admission; named и original positional injection сохранены, включая порядок
  consent authorizer/audit/tenant/history. Build/new pending object создаёт чистый
  local descriptor; actual public method возвращает named unavailable.
- 13 школьных authorization файлов физически перенесены в SchoolOrg namespace
  по дополнительному назначению root. Grant business source не остаётся Identity;
  admin/gov branches удалены из школьного слоя. Account validation в перенесённых
  membership methods unavailable до Identity ORM/query. Точный move ledger:
  `artifacts/A2/identity/school-moves.json` (original/new hashes и namespace).
- Fragment: 77 records, 24 bindings, 24 package commands, 7 middleware,
  8 реальных closure event handlers и exact direct-grant ability. Четыре local
  catalog commands active; 20 tooling/grant commands имеют отдельные named
  pending capabilities и console-only admission. Пустые owner routes/model
  policies/morph/schedules подтверждены настоящими registries. Root common
  compiler/schema поддержку pending binding/closure handler/ability выполнял
  другой исполнитель; общие файлы этим owner agent не менялись.

## Что действительно проверено

Pinned helper `scripts/hybrid/artifacts.py::target_php`, image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
PHP **8.5.8**, Laravel **13.31.0**. Network none, readonly checkout, writable
только task output, никаких DB connections/tests/migrations.

Literal reproducible commands из repository root:

```sh
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/identity/update-fragment.py
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/identity/run-probes.py
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/identity/scan-owner.py
git diff --check
```

Все четыре команды были реально запущены, exit 0. `run-probes.py` готовит
bounded fixture tree с 80 admitted packages и 7075 exact source files, вызывает
настоящие RuntimeApplication/Identity/AzGuard/Kernel providers, затем actual
container/alias/nested/registered factory, adapter methods, registered settings
callback и actual console command run. Это вручную выбранный fixture composition
с subset framework providers, **не preflight-validated production artifact boot**.

| Process | Assertions | Real unavailable cases |
|---|---:|---:|
| http | 285 | 93 |
| worker | 285 | 93 |
| scheduler | 285 | 93 |
| console | 346 | 113 |

Каждый процесс отдельный; cold fixture only. Actual own provider register/boot
receipts есть для Identity, Admin/API nested panels, AzGuard core/context.
Console исполнил один active local catalog command и 20 pending registered
commands через Command::run. Pending original command classes не autoloaded.
У stage физически отсутствуют foreign Modules и Chatom; foreign classloader
findFile отрицателен. Ноль **наблюдаемых** foreign autoload и admission effect counters.
14 pure build/new constructor cases, every pending method через direct method
и Container::call(instance), named/positional lazy injection, class@method
entrypoint проверены с throwing Audit/Settings/Moderation/Membership/Permission
constructor bindings. Эти witness factories не вызваны. Шесть consent read
cases (build/new × current/currentScoped/isGranted) отдельно дошли до ожидаемого
локального DB boundary, без audit resolution; их намеренные boundary attempts
сохранены отдельно от zero-effect admission counters, SQL не исполнялся.
DB — fail-fast Model connection trap; callbacks — supplied sentinel; audit
constructor — throwing binding. serialize/unserialize/failed/network/dispatch
counters в этой узкой поверхности не являются полной instrumentation всего
framework: generic semantic source harness остаётся отдельным prerequisite.

86 owned/moved PHP files прошли target `php -l` (включая existing Identity test
syntax, без выполнения tests). Четыре negative mutations реально отвергнуты:
missing early settings gate (hash refreshed only in mutant fixture) → DB trap;
stale provider callback → registrar hash rejection; missing direct method gate
→ DB trap; wrong unavailable reason → exact envelope assertion failure.

Общий compiler read-only check также реально запущен:

```sh
python3 - <<'PY'
import sys
sys.path.insert(0, 'scripts/hybrid')
from composition import compile_documents
_, report = compile_documents(strict=False)
print(report)
PY
```

Exit 0; 15 profiles/21 modules/56 pairs/333 records, 81 A1 attributed,
2005 pending. Source closure **pending**, runtime matrix **not_run**.
Текущий shared snapshot может измениться после этой записи другими lanes.

Initial failures сохранены как честные tool-output observations в
`artifacts/A2/identity/initial-failures.json`: ENOSPC; User fixture fill touched
schema; concrete beforeResolving был обойдён Laravel `raiseEvents:false` и
потребовал guarded factories. Старые raw probe logs заменены финальными receipts;
их неполные старые snapshots не заявляются acceptance proof.

## Независимый Major и исправление

Предыдущие 117/178 checks и direct-new только ExplicitSchoolContextResolver
не охватывали Container::build других классов. Реальный независимый target
challenge показал AuditPort constructor effect у AuditedContingentRead,
MergeDuplicateAccounts и AppendOnlyConsentService; SettingsPort constructor
у onboarding; PrivacyReviewAuthorizer выдал BindingResolutionException до
named capability. [Исторический challenge](../artifacts/A2/identity/independent-major-build-challenge.json)
сохранён с исходными counters. Method guards и optional однотипный AuditPort
не предотвращали container autowiring. У семи actions все constructor ports
теперь union defaults + typed lazy getters; старые claims не используются как
доказательство закрытия Major. Новые 285/346 checks независимо повторены reviewer, как и original five build
challenge, 14 extra checks, 6 consent local read boundaries, 4 mutations и lint86.
Независимый AST scan совпал с pending inventory 72/1373/185.
[Independent report](A2-identity-implementation-review.md).

## Coverage и оставшиеся зависимости

Pinned AST scan: **72 PHP files** (70 shipped Identity + 2 actual package
providers), **1373 syntactic sites**, **185 unresolved sites**, parse errors 0.
Inventory включает zero-site files, exact hash/span/symbol/site IDs; все
classifications pending. Полный package/runtime source set ещё должен пройти
common staged scanner/verifier. Unknown/dynamic targets не объявлены inert.
`source-closure-pending.json` — owner inventory, **не accepted coverage schema**.

Current common harness не принимает generic container/callback/event inert
admission; owner receipts не меняют source acceptance. Pending binding support
только структурный. 15 real artifacts, cached/cold 112 process boots,
authoritative projection classmap, full-site finite targets и независимые
semantic proofs — следующие integration prerequisites. B1/B2/B4/C1 заменяют
named pending school/Identity/audit operations реальными protocols.

School перенесённые classes ещё требуют school provider/contract attribution,
локального membership fact interface и Identity public account adapter; их
foreign declaration/body dependencies не объявлены school source-closed.
Следующие out-of-owner callers не менялись: `tests/Feature/Identity/SchoolContextTest.php`,
`tests/Feature/Identity/AuditedContingentReadTest.php`,
`tests/Feature/Government/MinistryAccessTest.php`; SchoolOrg/Contingent bindings
и policies со старыми Identity membership Contracts — school lane/C1.
Platform AccountRetentionClock consumers — B2/B4. Existing feature DB suite и
legacy global tests не запускались; изолированность для них не доказана.

## Узкий independent review request

Проверить ownership после 13 moves; platform account permissions и merged-user
rule; lazy audit resolution при наличии throwing AuditPort; ранний settings
admission; guarded interface/concrete factories при `raiseEvents:false`; actual
command role admission и отсутствие original constructor; exact closure/event/
ability origins; completeness inventories и честные limitations effect probes.
Автор не является единственным reviewer. Commit/push не выполнялись.

[Evidence index](../artifacts/A2/identity/evidence-index.json).
