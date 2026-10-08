# A2 — исполнимые batches закрытой композиции

Дата: 2026-10-08. **Draft для независимого review; не implementation proof.**
Основание: принятый A1 (`8aed37a`, `7643a0a`), `A-detail.md`, `contracts.md`,
канон `architecture/manifests/`. Проверены cwd/Git root: только Edufy.
Код, vendor, БД и контейнеры при подготовке не менялись; boot/tests не запускались.

## Граница результата

A2 создаёт настоящую локальную композицию 21 модуля в 14 owners + admin:
все собственные providers, bindings и регистрации имеют явное решение;
15 конечных составов source/package/autoload и 56 runtime/process составов.
Boot/trace не требует БД, Redis, HTTP соседей или B2/B3. Реестр и доступные
локальные действия остаются настоящими; незавершённые операции имеют
поимённый unavailable до побочного эффекта. Нельзя заменить provider целиком
пустым skeleton, пересоздать бизнес-правила в kernel или подключить fake.
`behavior_ready` остаётся false до соответствующих B/C доказательств.

V1/V2 обязательны в A2. V3 ограничивает проверки: boot matrix не объявляется
PostgreSQL integration; unit/application doubles разрешены только отдельной
test composition. Реальные service schemas/FK/resources — A3/A4.

## 1. Общий контракт между исполнителями

Расширить канон, сохранив A1 inventory как evidence, а не allowlist:

| Файл | Смысл/обязательные поля |
|---|---|
| `architecture/manifests/composition.json` | `schema_version`, `catalog_version`, `profiles[profile].processes[role]`; ordered framework/kernel/package/owner providers; aliases; exact config files; routes/middleware; commands/schedules/jobs; handlers/policies/morph/FSM/lifecycle/settings; migration paths; capability IDs; expected static classes |
| `architecture/manifests/activation.json` | Каждая A1 registration ID: `source`, `category`, `owner`, `roles`, `disposition` (`active`, `pending_capability`, `declaration_only`, `replaced`), `target_id`, reason и slice. Calls to `app()` внутри action не выдавать за active registration |
| `architecture/manifests/contracts.json` | Exact exported file/FQN/hash + owner/version/consumers/dependencies/kind; локальные callback interfaces отдельно от wire DTO/schema; никаких wildcard `Contracts/**` |
| `architecture/manifests/kernel.json` | Из candidate в accepted exact technical source list, hashes/dependency closure, old→new physical paths; каждое расширение отдельно reviewed |
| `architecture/manifests/capabilities.json` | `id`, owner, entrypoints, dependency/seam IDs, implementation slice, `available`/`unavailable`, stable reason; пакет отсутствует → конкретная capability unavailable |
| `architecture/manifests/artifacts.json` | exact source/package roots, kernel/contract exports, approved dynamic dependencies; исключённые owner surfaces с seam и unavailable outcome; формат подробнее в artifact draft |
| generated root `artifact.json` | immutable revision, runtime, composition digest, source/package/autoload/config/contracts digests и exact file inventory; один owner, допустимые process roles; путь не задаётся произвольным HTTP input |
| generated cache `identity.json` | runtime/process/revision/composition/artifact identity; generation; точные имена PHP files + SHA-256; никаких сериализованных PHP objects/closures |

Канон хранит относительные пути без `..`; неизвестные поля/owners/roles,
повторные IDs, несуществующие active targets, wildcard и foreign executable
targets — ошибки. Ordered provider list учитывает Laravel framework base
providers и вложенные регистрации package panels, не только bootstrap list.
Provider и package trace сверяется со списком exact FQN, а не prefix allowlist.

Исходный `profiles.json` задаёт ровно 56 пар. `APP_PROCESS` означает роль
процесса, а не `PHP_SAPI`: сборка кеша HTTP через console kernel сохраняет
`APP_PROCESS=http`. Build/test context — ортогональный runner context,
не новый runtime `core`, не дополнительная production process role.

### Freeze 1: интерфейсы для A2.0 и параллельных lanes

**Имена и shapes ниже — общий implementation contract до review поправок.**
Generated root receipt называется `artifact.json` (не `runtime/artifact.json`).
`composition_path` в receipt точно `runtime/composition.json`. Repository
канон `composition.json` содержит global `records` object ID→typed record и
`profiles` object:

```text
profiles.<runtime> = {
  modules: [moduleName],
  processes: {
    <role>: {
      providers: [FQN], packages: [composerName], aliases: {alias: FQN},
      config: [relativePath], records: [recordID], migration_paths: [relativePath]
    }
  }
}
```

Final artifact получает derived owner-only `runtime/composition.json` той же
формы (один `profiles.<runtime>` + только referenced records всех его roles),
без full ledger/neighbor descriptors. Fingerprint — canonical selected process
и referenced record/source/contract/package hashes; никакого self-digest.
`contracts.json` exact entries: `{class, source:{path,sha256}, owner, version,
consumers, dependencies, kind}`. `kernel.json.files` сохраняет existing shape
и добавляет `destination` для physical move; файл нельзя одновременно ship
из source и destination. Receipt/source manifest связывает эти projections
с исходным repository canon digest.

Fragment path: `architecture/composition/<runtime>.json`; integrator-owned
`architecture/composition/framework.json` и `kernel.json` описывают общую
технику. Fragment не содержит PHP closures и не воспроизводит FSM правила:

```json
{
  "schema_version": 1,
  "runtime": "government",
  "modules": ["Government"],
  "records": [{
    "id": "government.provider",
    "a1_ids": [],
    "kind": "provider",
    "processes": ["http", "worker", "scheduler", "console"],
    "provider": "Government\\GovernmentServiceProvider",
    "target": "Government\\GovernmentServiceProvider",
    "source": {"path": "Modules/Government/src/GovernmentServiceProvider.php", "symbol": "Government\\GovernmentServiceProvider", "sha256": "<source-sha256>"},
    "disposition": "active",
    "capability": null,
    "depends_on": ["kernel.registrars"]
  }]
}
```

`kind` enum: provider/binding/config/route/middleware/command/schedule/job/
handler/policy/morph/fsm/lifecycle/settings/attachment/migration/package/alias.
`target` — FQN/route-name/command-name либо exact path по kind; дополнительные
kind-specific поля typed schema (`abstract` для binding, `event` handler,
`model` policy, `path` migration и т.п.), неизвестные поля отвергаются.
`depends_on` — record IDs, а не загрузка всех providers соседнего owner.
`disposition` pending требует capability ID; replaced — replacement ID;
source hash относится к новым source bytes, A1 ID сохраняет прежнюю evidence.
Compiler сортирует dependencies и собирает process lists; цикл запрещён.
Файлы.fragments не являются runtime authority: runtime читает compiled
`composition.json` и immutable artifact receipt. Все record IDs уникальны
в программе. Actual registration instrumentation привязывает вызов к ID;
непривязанный вызов — failure, даже если класс принадлежит своему owner.

**P1: замыкание проверяется по моменту исполнения ссылки.** Для каждого
source edge поле `load_stage` = `declaration` / `boot` / `active_resolution`
/ `inert_body`. Первые три стадии обязаны замыкаться на owner/kernel/exact
exported contracts/allowed packages. В частности extends/implements/traits,
attributes/default expressions и реально используемые type signatures нельзя
спрятать за readiness flag; foreign executable source ради них не добавляется.
`inert_body` допускается в сохранённом owner файле только с `seam_id`,
`operation_id`, `admission_record_ids` и proof, что каждый зарегистрированный
route/command/job/handler/FSM вызов этого тела сначала даёт unavailable.
Simple unused `use` не равен фактическому autoload, но также атрибутируется.
Если body reachable без admission, это A2 failure: изменить узкий seam либо
исключить owner surface с явным unavailable, а не объявить весь файл закрытым.
Тест делает deliberate pending invocation с foreign-source/side-effect
sentinel: исключение CapabilityUnavailable возникает **раньше** разрешения
отсутствующего foreign class и до эффекта. Этот допуск сохраняет исходный
business body до B/C, не переносит foreign executable в artifact и не обещает
готовность бизнес-протокола. Материализатор и runtime verifier используют одну
эту классификацию; полный lexical import count сам по себе не acceptance gate.

PHP signatures (не network API):

```php
// Edufy\Kernel\StateMachine\StateMachineRegistrar
public function register(string $subjectType, string $modelClass, array $edges, ?NamedStateCarrier $carrier = null): void;
public function registerCreation(string $subjectType, string $edge, Closure $transitionFactory): void;
// Edufy\Kernel\Lifecycle\LifecycleRegistrar
public function register(string $model, string $policy): void;
public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void;
// Platform\Contracts\SettingsScopeRegistrar: existing exact interface moves physically, FQN unchanged
public function registerScope(string $level, callable $authorize): void;
public function registerParents(string $level, callable $parents): void;
// Edufy\Kernel\Attachments\AttachmentRegistrar: owner-local closures only
public function register(string $attachableType, Closure $visibility, ?Closure $archivePolicy = null, ?Closure $namedFileReferences = null): void;
// Edufy\Kernel\Lifecycle\RetentionReaderRegistrar: resolution deferred to execution
public function register(string $id, string $readerClass, Closure $factory): void;
// Every concrete local registrar, for evidence without invoking callbacks:
public function snapshot(): array;
```

Concrete registries: existing exact-classmap `Platform\Infrastructure\StateMachine\StateMachineRegistry`
implements StateMachineRegistrar; new `Edufy\Kernel\Lifecycle\LocalLifecycleRegistry`,
`Edufy\Kernel\Settings\LocalSettingsScopeRegistry`,
`Edufy\Kernel\Attachments\LocalAttachmentRegistry`,
`Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry`. Их `snapshot()`
возвращает sorted descriptors с реальными local classes, scalar edge metadata
и callback source path/line; callbacks не вызываются ради snapshot. Creation
factory snapshot содержит subject/edge/source и `execution_resolved=false`;
проверка исполнения factory отдельная и не объявляется пройденной при boot.
Существующие `PersonalDataSubjectResolvers::register($resolver)` и
`TenantSqlOwnerExemptions::register($exemption)` сохраняют exact interfaces;
в registrations разрешены лишь constructor-free owner instances. Для иной
конкретной найденной цепи добавить reviewed lazy factory API, не обход guard.
Новые технические PHP files в A2.2 ограничены четырьмя новыми registrar interfaces,
четырьмя new Local*Registry implementations и `KernelServiceProvider`
(`Edufy\Kernel\KernelServiceProvider`); StateMachineRegistry — existing move,
SettingsScopeRegistrar — existing interface move. Exact old-FQN moves
`StateMachineRegistry/HasStateMachine/StateMachineSqlGuard` дополняют A1 10.
Иные technical candidates из §4 требуют явного manifest addition/review;
они не подразумеваются wildcard разрешением и не являются prerequisite
для начала owner registration edits. Execution engines B/C не входят в
этот registrar API freeze.

Selector stdlib function `edufy_runtime_preflight(string $basePath): array`
возвращает `{runtime, process, revision, composition_sha256, artifact_sha256,
cache_root, storage_root, context}`; повторный вызов обязан вернуть ту же
identity. `context` = runtime/build/test, только harness задаёт build/test,
role admission остаётся обязательным. `RuntimeSelection::fromReceipt(array)`
создаётся после autoload и повторно сверяет immutable values. Preflight
dependencies require по exact bootstrap file paths, без Composer.

Cache root точно `storage/runtimes/<runtime>/<process>/<revision>/<composition>/bootstrap`;
имена: `config.php`, `routes-v7.php`, `events.php`, `services.php`, `packages.php`,
`identity.json`. `storage_root` — соседний `.../storage` под той же identity;
owner persistent uploads/exports имеют отдельные явно заданные paths.
Receipt `identity.json` = `{schema_version:1, runtime, process, revision,
composition_sha256, artifact_sha256, generation, files:{<basename>:<sha256>},
absent:[<basename>]}`. `files` и `absent` покрывают все пять cache kinds ровно
один раз; routes может быть absent по role, все прочие в cached acceptance
присутствуют. Cold boot допускает только полностью отсутствующую generation
либо receipt с честно перечисленными absent outputs; каждый automatic writer
atomically обновляет **свой** output+receipt в изолированной generation.
Final generation read-only; конкурентный runtime не дописывает final caches.
`CacheIdentity::path(string $kind): string` проверяет identity/path/digest перед
возвратом framework getter, `write(string $kind, string $contents): void`
публикует output в mutable build/cold generation и receipt под lock.

## 2. Batches и владение путями

| Batch | Порядок / результат | Единоличное владение путями | Acceptance |
|---|---|---|---|
| A2.0 schema | первый; schema/IDs/fingerprint/protocol registrar freeze | integrator: `architecture/manifests/{composition,activation,contracts,capabilities,kernel}.json`, validator changes `scripts/hybrid/catalog.py` | malformed/foreign/duplicate/unknown negatives; 21/15/56 |
| A2.1 bootstrap/cache | после A2.0; selector, actual application, closed caches/build commands | composition: `bootstrap/**`, `app/Runtime/**`, `artisan`, `public/index.php`, root `routes/**`, neutral `config/**` | pre-autoload/pre-cached-PHP failures; role boot; cache roundtrip |
| A2.2 kernel extraction | после A2.0; реальные process-local регистрационные структуры | kernel: `packages/kernel/**`, только согласованные исходные Platform files из §4; `Modules/Platform/src/PlatformServiceProvider.php` | no owner state/import; lazy construction; actual registrars retain rules |
| A2.3 owners | после интерфейсов A2.1/2; параллельные непересекающиеся lanes §5 | каждому lane только перечисленные `Modules/<Owner>/**` и его fragment `architecture/composition/<runtime>.json` | local real registration tests, pending operations before effects, foreign negatives |
| A2.4 artifact/package | после schema; подготовка параллельно, final после owners | artifact: `composer.json/lock`, `docker/**`, `scripts/hybrid/{artifacts.py,composer-projection.php}`, `packages/contracts/**`, package closure/provenance | positive final-source list, rebuilt Composer metadata, physical negatives |
| A2.5 matrix | после integration A2.1–4 | независимый verifier: `scripts/hybrid/verify-composition*`, `tests/Architecture/Runtime/**`, A2 proof artifacts | ≥112 actual boots + role/registration/cache/package negatives |

Интегратор принимает изменения общего канона из owner fragments; owner
agents не редактируют чужие modules, root bootstrap/config/composer или status.
Для cross-owner **перемещения** один агент владеет обеими сторонами либо
integrator выполняет точный согласованный move; не делать конкурентные копии.
Новые source paths отражаются в A1 scanner receipts; immutable baseline и
старые source references не переписываются как будто это новый runtime proof.

## 3. Bootstrap и кеш: конкретный механизм

Новые классы composition lane: `App\Runtime\RuntimeSelection`,
`CompositionManifest`, `RuntimeApplication`, `RuntimeConsoleKernel`,
`CacheIdentity`, `ClosedPackageManifest`, `SealedProviderRepository`,
`CompositionTrace`, `CapabilityUnavailable`, `UnavailableAction`,
`RegistrationScope`, `RuntimeRouter`, `RuntimeConsoleApplication`,
`CompileConfigCache`, `CompileRouteCache`, `CompileEventCache`.
Selector entrypoint — `bootstrap/runtime.php`, чистый PHP без Laravel/autoload.

1. `artisan` и `public/index.php` сначала читают selector/JSON artifact,
   **раньше `vendor/autoload.php` и нынешнего maintenance PHP require**.
   Внешняя среда обязана передать APP_RUNTIME и APP_PROCESS; отсутствующее,
   пустое, несовместимое либо противоречивое getenv/`$_ENV`/`$_SERVER` значение
   отвергается. `.env` не является неявным fallback selector. Revision берётся
   из artifact; пользовательский APP_REVISION не подменяет его. HTTP entrypoint
   принимает только http; CLI wrapper связывает worker/scheduler/realtime/console
   с разрешённой command surface. Direct `bootstrap/app.php` повторяет idempotent
   validation; test/build harness также входит через selector до autoload.
2. Identity включает `(runtime, process, revision, composition digest,
   artifact/package/autoload digest)`. Cache path:
   `storage/runtimes/<runtime>/<process>/<revision>/<composition>/bootstrap/`.
   Storage, compiled views, maintenance state, temp/exports/logs и Redis prefix
   получают owner namespace; Files bytes не становятся общим storage volume.
   Все `APP_CONFIG_CACHE`, `APP_ROUTES_CACHE`, `APP_EVENTS_CACHE`,
   `APP_SERVICES_CACHE`, `APP_PACKAGES_CACHE`, `LARAVEL_STORAGE_PATH` обходы
   либо совпадают с рассчитанным путём, либо вызывают ошибку. Views config
   также не возвращается к общей `storage/framework/views`.
3. `CacheIdentity` читает JSON и bytes/hash каждого существующего cache PHP
   **без require**. Foreign identity, отсутствующий digest, лишний PHP, path
   escape/symlink в чужой cache root — ошибка до cached code. Хеш не называется
   подписью: защита от перепутанных composition/cache, не sandbox от владельца FS.
   Final cache generation immutable/read-only; создаётся atomically в staging
   и публикуется целиком. Guarded application getters повторяют проверку перед
   framework read; writable untrusted shared cache dirs не допускаются.
4. Создать `RuntimeApplication` + `new ApplicationBuilder($app)` явно.
   Не использовать `Application::configure()` с неявными `withCommands()` и
   `withEvents()`; применять `withEvents(discover:false)`, explicit providers,
   explicit routes. `RuntimeConsoleKernel` отключает directory discovery;
   command names/classes берёт из manifest. `withCommands([])` **не** отключает
   обнаружение: installed framework подставляет `app/Console/Commands`.
   Framework provider set зафиксирован для установленной версии, включая
   registrations при constructor/boot и allowed deferred providers.
5. `RuntimeApplication::registerConfiguredProviders()` сохраняет Laravel
   ordering/deferred semantics, но применяет `SealedProviderRepository` и
   сверяет точный list. `ClosedPackageManifest` читает approved package JSON,
   не сканирует installed extra во время boot; provider/alias lists exact.
   Его `build()` и `SealedProviderRepository::writeManifest()` записывают
   только собственный artifact/identity и сразу digest receipt. Это устраняет
   cold-first-boot: Laravel сам пишет packages/services, и следующий boot
   обязан проверить их, а не «доверять отсутствующему sidecar».
6. `composer.extra.laravel.dont-discover=["*"]`. Удалить обходы через stock
   `ComposerScripts::postAutoloadDump/prePackageUninstall` и глобальный artisan
   discovery. Composer install/dump в build tooling выполняются `--no-scripts`;
   явный in-project hook валидирует target artifact, затем вызывает closed
   manifest builder. Native `package:discover` не обходит allowlist. Никакого
   boot во время dependency solve; отсутствующий selector сообщает ошибку.
7. Cache build runner получает target pair + immutable artifact, создаёт
   отдельную staging generation, запускает **собственные closed compile
   commands**, не native command `handle()`, в отдельных
   child PHP processes; сохраняет **target APP_PROCESS**, даже когда Laravel
   использует Console Kernel. Только разрешённые build commands; этот context
   не разрешает serving/worker и не отключает foreign/cache validation.
   `CompileConfigCache` использует framework `getFreshConfiguration()`,
   сериализует массив, вызывает `CacheIdentity::write('config', $bytes)`,
   и только после этого проверяет generated file через guarded path/require.
   Native ConfigCacheCommand::handle() недопустим: он сам делает require
   сразу после записи, до внешнего sealing. `CompileRouteCache` использует
   `getFreshApplicationRoutes()/buildRouteCacheFile()`; `CompileEventCache` —
   `getEvents()`; оба записывают через CacheIdentity. Это тонкие subclasses
   installed framework commands с собственным handle, не копия cache engine.
   Fresh-app require `bootstrap/app.php` всегда проходит тот же preflight,
   поэтому старые либо вновь созданные PHP outputs проверяются **в текущем**
   child до исполнения, а не только перед следующим child. Непустой
   staging cache без валидного receipt не принимается как свежий.
   Для ролей без routes route cache отсутствует и явно отмечен absent, а не
   добавляется HTTP surface ради `route:cache`. Config/events/services/packages
   имеют доказанный roundtrip в каждой роли. Не публиковать промежуточную
   generation при падении команды. Native runtime cache mutation commands
   (`optimize`, `*:clear`, `*:cache`) запрещены; build runner получает только
   explicit Compile*Cache commands и closed package/service writers.
   Точное решение clear: новая сборка полного cache bundle начинает fresh
   isolated generation; её Compile* children сохраняют outputs предыдущих
   children и проверяют их receipts. Final publication только для полного
   bundle config/routes/events/services/packages согласно role.
   Compile*Cache overrides не вызывают stock `*:clear` handles. Native clears
   не входят даже в build command list; failed generation удаляется целиком
   bounded runner cleanup. Никакого cache-delete без обновления identity.
8. Root `routes/console.php` разбить: school commands/schedules переезжают в
   соответствующий module, relay — platform technical delivery surface.
   Scheduler регистрирует свои tasks; обычный console не получает scheduler
   side effects. `BootstrapCommand` вызывает Identity/SchoolOrg и не попадает
   автоматически во все profiles. HTTP routes отсутствуют у worker/console,
   кроме отдельного health surface, если он явно задан role manifest.

Installed framework evidence: `Foundation/Application.php:241,870,1290`,
`Configuration/ApplicationBuilder.php:82,100,334`,
`Bootstrap/LoadConfiguration.php:36`, `Bootstrap/RegisterProviders.php:30`,
`PackageManifest.php:99`, `ProviderRepository.php:86`,
`Console/ConfigCacheCommand.php:85`, `Console/RouteCacheCommand.php:95`,
`Foundation/ComposerScripts.php:54`. Проверять код именно установленной версии;
generic совет «set env cache path after boot» здесь недостаточен.

## 4. Kernel: перемещения, а не копии бизнеса

Переместить 10 точных файлов `kernel.json` в `packages/kernel/src/` с сохранением
старого FQN и **exact classmap**: `AuditKey`, `AuditRecord`, `EventEnvelopeData`,
`TenantContext`, `NamedTransition`, `NamedCreationTransition`, `NamedStateCarrier`,
`PersonalData`, `ModelSnapshot`, `StateMachinePolicyDenied`. Старую реализацию
удалить после move; импортирующие business files не переписывать массово.
Это physical ownership, не разрешение на PSR-4 `Platform\\` в чужом artifact.
Если позже вводится новый FQN, compatibility alias разрешён только для этой
точной pure class; alias чужой User/File/model запрещён.

Минимальные дополнения после dependency review:

- `StateMachineRegistry`, `HasStateMachine`, `StateMachineSqlGuard` — локальный
  технический FSM registry/guard. Регистрация проверяет **свои настоящие**
  model subtype/traits; class strings не заменяются фиктивными descriptors.
  Добавить narrow `StateMachineRegistrar` (`register/registerCreation`) и
  перевести owner registration constructors на него. Не разрешать `NamedStateMachine`
  + AuditRepository + TenantContextResolver только для регистрации рёбер.
- `LifecycleRegistrar/LocalLifecycleRegistry` хранят exact local model/policy/
  erasure-handler descriptors; выделить единственную реализацию регистрации
  из `RegistryImpl`. Platform `RegistryImpl` делегирует ей, сохраняя orchestration.
  `forEachContext()` с global school traversal и identity-last erasure ordering
  остаётся stateful coordinator; не переносить целиком в общий kernel.
- `SettingsScopeRegistrar/LocalSettingsScopeRegistry` — owner callbacks как
  локальные descriptors/factories. В `SettingsScopeRegistry` разделить хранение
  callback maps и выполнение chain/authorize/SQL locks. School/region ancestry
  и `SettingsResolver`, `SettingsCatalog`, `EloquentScopeLevelRegistry` остаются
  Platform business/state; kernel не воспроизводит hierarchy/defaults/policy.
- `LocalAttachmentRegistry` — техническая owner registration surface с
  local visibility/archive/named-reference descriptors. Files
  `AttachableRegistryImpl` и его binding/download decisions остаются Files.
  В чужих owners заменить **registration** API на локальный; не регистрировать
  owner closures внутри Files process. K2/remote object authorization остаётся B3.
- Аналогично narrow local registrars для personal-data resolvers, retention
  readers и tenant SQL write owners/exemptions. Перенести только exact reviewed
  generic registry classes и pure interfaces; не переносить
  `CommunicationsRetentionGuard::REASON_PRIORITY` как «техническую настройку».

`NamedStateMachine` execution engine допускается к отдельному точному shared
technical extraction без бизнес-рёбер; его `AuditPort/TenantContext` реализации
должны быть owner-local. Пока audit/settings/event/auth/Files dependency не
готова, связанные operation IDs unavailable до action, а регистрация FSM
остаётся полной. A2 не создаёт «успешный» audit/event sink. Новая generic
registry проверяет duplicate/type/owner правила и даёт наблюдаемый snapshot;
она не подменяет execution adapter.

`PlatformServiceProvider` становится provider **только platform**: settings,
audit state, erasure/retention coordinators, technical delivery persistence,
platform migrations/routes/commands. Общий `KernelServiceProvider` регистрирует
только принятый technical list. Нельзя делать kernel = весь Platform минус models.

## 5. Все owners: реальные регистрации и конкретные разрывы

Каждый из 21 существующего `<Module>ServiceProvider` остаётся owning module
entrypoint. Provider использует `RuntimeSelection`/composition registrar для
role-specific activation и ленивые factories для executable dependencies.
Вынести `boot()` регистрационные блоки в module-local
`Infrastructure/Composition/<Module>Registrations.php` только когда это
упрощает real provider; не переписывать бизнес-actions. Все bindings и dormant
registrations получают disposition; необъяснённое исчезновение запрещено.

| Lane / runtime | Модули/providers | Обязательный bounded seam |
|---|---|---|
| school | SchoolOrg, Contingent, Timetable, Journal, Analytics | сохранить внутренние service-local порты/модели/события; registrar-only FSM/lifecycle/settings/files; school schedules из root console; Journal SQL guard присоединять на ConnectionEstablished, без boot DB::connection |
| government | Government | собственные GovPanel/permission classes; lazy FSM; собственные geography/settings callbacks; local SQL guard через connection event; чужие school projections/Identity/Files pending поимённо |
| academy | Clubs | локальные membership/FSM/file/lifecycle; school schedule overlap/Identity/Files/commerce — explicit pending capability |
| learning | Tutoring | настоящий существующий skeleton provider; только http/console; отсутствие продукта честно отражено, никаких выдуманных workers |
| content | ContentStudio, Library | существующие внутренние owner связи; production FSM/attachments/local retention registration; Library skeleton сохраняется; remote AI/moderation/commerce/Files pending |
| community | Social, Messenger | Chatom только здесь; local messenger panels/policies/morph/broadcast descriptors; PrincipalChatable adapter; production SocKit capability unavailable, FakeSocialDriver только test |
| moderation | Moderation | локальные moderation FSM/holds/subscribers; owner-local permissions, не direct чужие AzGuard grants; ModKit adapter pending, policy callbacks соседей не загружаются |
| commerce | Billing, Marketplace | обе локальные реализации money/entitlement остаются здесь; production fake payment запрещён; Tariffler/межсервисные workflow pending; Files/Identity не подключать source |
| ai | AiCore | локальные run FSM/bindings и локальные registry descriptors; AgenTools/Loqum/ControLLM gaps блокируют соответствующее выполнение; не fake token/LLM answer |
| identity | Identity | удалить `User implements Chatable` и Chatom методы из Identity User; scoped Principal contract; локальные credentials/auth/session; school-membership authorization moved к school, не копируется |
| files | Files | настоящий local storage/scan/binding provider; регистрации чужих visibility callbacks заменяются owner contract seam; pending scanner остаётся pending, не clean; локальный lifecycle/SQL exemption |
| notifications | Notifications | categories/channels/notification handlers local; business recipients/Identity/settings/Files pending; category registration учесть в BF-02 guard |
| public | Showcase | только свои pages/read models/routes + worker/console; нет scheduler; private owner lookup pending |
| platform | Platform | stateful provider из §4 только этому runtime; global event/model scanning устранить, tenant/lifecycle orchestration не запускается при boot |
| admin | нет modules | собственный BFF HTTP composition и console tooling; ни Identity provider, ни AzGuard grant DB; Principal + API dependencies unavailable до контрактов |

Source-backed поправки provider lane, которые нельзя заменить общим
«сделать lazy» (пути ниже относительно соответствующего `Modules/<Module>/src`):

- Contingent: `Domain/Fsm/{ExpulsionMachine,ClassTransferMachine,
  ClassGroupMembershipMachine,TransferMachine,LeaveMachine,LeaveEpisodeMachine,
  PromotionMachine,EducationFormMachine,AttestationMachine,VettingMachine}.php`
  и остальные обнаруженные constructor-bearing FSM. `ExpulsionMachine`
  сейчас захватывает `ExpulsionProcessHandler/CanManageSchoolTransition`;
  цепь до EventBus/EventRegistry идёт при boot. Перенести **resolution** в
  action/policy/guard closures, сохранив единственный набор `NamedTransition`
  и его реальные имена/from/to в actual registry trace. Не откладывать весь
  список рёбер до первого исполнения и не создавать второй JSON набор правил.
  `ClassGroupMember` принадлежит SchoolOrg: допустим school service-local,
  отдельная Contingent module-test composition требует явного double.
- Journal: `Domain/Fsm/SubmissionMachine.php` eagerly captures
  `JournalPolicy/JournalEvents`; использовать уже предусмотренный lazy
  resolver при сборке transitions. В provider не конструировать
  `Application/Finalization/StatementAttachmentPolicy.php` до выполнения:
  его chain идёт в `StatementRetentionPolicy/StudentEducationLifecycle/
  ArchiveAttachments`. SQL guard подключить через ConnectionEstablished;
  уже созданные connection objects можно обработать без создания новых.
- ContentStudio: убрать чужие `School/SchoolClass` morph entries; сохранить
  собственные. `KbEntryStateChanges/ContentModuleStateChanges` не должны
  захватывать `KbPublishContext/ModulePublicationContext` при boot.
  `ContentProviderBootstrap::registerDefaults()` сейчас включает fake video/
  TTS: выделить test-only registration; production operations unavailable.
- AiCore: `AiCoreServiceProvider` не выполняет cross-runtime
  `extend(Identity\\Contracts\\ConsentService)` (`ConsentCeilingRelay`).
  Зафиксировать consent event/API seam. Импорт
  `Billing\\Infrastructure\\Gate\\SlotReservationRepository` не объявлять
  экспортируемым контрактом: требуется owner public reservation port,
  до C4 выполнение unavailable.
- Identity: `Infrastructure/Authorization/MembershipPermissionLayer` →
  `MembershipRoleSource` → `SchoolMembershipReader` не разрешается загрузкой
  Contingent provider. School-owned grant logic переносится к school,
  Identity-only operation получает public membership protocol seam.
- Marketplace: `Billing\\Application\\Webhooks\\WebhookProcessingObserver`
  допустим как точная commerce-local integration, поскольку Billing и
  Marketplace один owner; в isolated Marketplace module composition требует
  явного test binding. Это не разрешение копировать Billing actions.
- Files: `AttachmentRetentionHoldReader` не имеет constructor и не делает
  query при одной регистрации; его прежнюю registration сохранить локально.
  `skipReason()`/foreign named-reference scanning — отдельная execution seam.
- SchoolOrg/Timetable: CalendarDay→ScheduleRecalculator listener resolve
  происходит при событии, не provider boot; сохранить реальную school-local
  связь и учесть в manifest. Notifications `NotificationBus` factory также
  lazy; не объявлять его sending dependencies проверенными одним boot.

### Auth и package callbacks

`config/auth.php` сейчас содержит Identity User, `config/az-guard.php` — panels
Identity+Government, `config/chatom.php` — Identity User. Это разные owner
config fragments; neutral root config не импортирует foreign classes.
Identity оставляет Eloquent credential provider только у себя. В остальных
HTTP profiles `PrincipalGuard`/`PrincipalUser` реализуют framework auth
interfaces над scalar Principal DTO. `PrincipalResolver` до B2 явно unavailable;
простой actor_id/header не даёт authenticated principal. Очередь/console
не получают пользователя по умолчанию.

AzGuard `panels=[]` в package config, точные owner panel providers регистрируются
composition; discovery/attribute scans глобального app/Modules запрещены.
Identity Admin/API панели остаются Identity; school AppPanel и необходимые
school role/permission classes **перемещаются** к SchoolOrg при доказанной
принадлежности; Government GovPanel остаётся Government. Не переносить вместе
все Identity authorization classes: account-platform правила принадлежат Identity.
Package provider final и не наследуется; использовать его documented config и
явные bindings, не копировать AzGuard authorization engine.

**Package role admission — конкретный общий механизм.** Installed final
`ChatomServiceProvider::boot()` безусловно вызывает registerHttpStack и
добавляет шесть commands при runningInConsole; config не умеет отключить
эти регистрации. Поэтому один allowlist после boot недостаточен:

- `RuntimeApplication::register()/bootProvider()` открывает `RegistrationScope`
  с provider FQN + role и закрывает его в finally, включая вложенные providers.
  `RuntimeRouter` устанавливается binding до package boot. В `addRoute()`
  сверяется `(provider, methods, normalized URI, controller action)` с record.
  Active record добавляется в настоящую RouteCollection; known record другой
  роли возвращает обычный **неприсоединённый** Route object для корректного
  fluent `name()/middleware()` и попадает в excluded-registration trace.
  Unknown record немедленно запрещён. Это не removal после resolve controller;
  HTTP controllers не конструируются ради фильтрации. Middleware aliases
  проверяются аналогично в `aliasMiddleware()`; package policies/migration
  metadata могут быть явно active во всех roles, если это требуется package.
- `RuntimeConsoleKernel::getArtisan()` создаёт `RuntimeConsoleApplication`;
  его `resolve($command)` проверяет exact class/role **до** parent reflection,
  `make()` и заполнения commandMap. Поэтому отложенный
  ServiceProvider::commands→Artisan::starting callback не обходит admission.
  Шесть Chatom command classes имеют explicit records: Install/MakeExtension/
  MakePanel/PanelMigrations — build/tooling only, Relay/Prune — лишь назначенные
  owner roles и capabilities. Unknown classes запрещены; известные off-role
  классы trace как suppressed, не попадают в container command loader.
  `addCommand()` покрывает instance/callable additions; source construction
  до этого метода запрещено для off-role package command и проверяется trace.
- Cached routes также проходят allowed record comparison при загрузке
  validated cache; foreign/off-role routes не принимаются лишь потому, что
  config/services fingerprint совпал. HTTP/cache build Console Kernel
  сохраняет ту же role admission, а builder commands добавляются отдельно
  exact build-context списком. Probe обязан доказать, что package HTTP routes
  и CLI tools физически отсутствуют в соответствующих active registries.

Этот механизм исполняет настоящие package register/boot и не копирует их
бизнес-логику. Собственные module providers заранее используют role manifest;
suppression нужен для известных неуправляемых package registration sites,
не является universal «ignore unlisted» fallback. Source `loadRoutesFrom`
может читаться ради деклараций package, но его controller body не исполняется;
все такие include paths находятся в artifact closure и trace.

Chatom user contract проверить на фактические методы/resolution установленного
пакета. `Messenger\Infrastructure\Chatom\PrincipalChatable` содержит display
snapshot/id, не Eloquent proxy User и не локальную копию credentials. Если
конкретная Chatom операция требует Eloquent user relation, её adapter/entrypoint
остаётся unavailable до C5/B2; нельзя назвать DTO достаточным без contract test.

`EventRegistryReader` сейчас проверяет `is_subclass_of` каждого event class и
требует global subscribers. Разделить pure wire schema catalog и local
event/handler registration. Чужие schemas допускаются как JSON без executable
class/handler names. Local publisher/consumer mappings загружаются только у
owner; pending cross-owner delivery не исполняется синхронно.
`PersonalDataCatalog::models()` больше не сканирует весь `Modules` через
reflection: exact local model catalog из composition, с сохранением проверки
PersonalData attributes на этих реальных моделях.

### Незавершённые операции

Один `CapabilityUnavailable` envelope хранит operation/dependency/owner/reason;
HTTP → 503 со стабильным code, command → ненулевой exit, worker → явный retry/
blocked outcome, не ack успех. Generic renderer общий; **решение о readiness**
задаётся поимённо owner manifest, не `catch(Throwable){ unavailable; }`.
Закрытая route на время pending указывает на `UnavailableAction`, сохраняя
original action metadata, поэтому Laravel не конструирует foreign-dependent
controller до middleware. Аналогичные admission checks перед command handler,
job deserialization/execution и FSM transition. Нельзя отключить все routes/
bindings одним `if runtime != legacy` и назвать это завершённой A2 composition.

Граница exported contracts: scalar DTO/enums/interfaces из reviewed exact list
можно физически перенести в `packages/contracts/<owner>/...`, сохранив owner
и старый FQN через classmap. Domain ORM, callback implementations, permissions,
business validators, provider classes туда не входят. Локальные PHP callback
interfaces не объявляются сетевым API. `CanonicalAccountResolver` сейчас mixed:
`effectiveId/historyIds` → API, `assertWritable` → K1. A2 фиксирует split и
typed unavailable consumer adapters; реализация K1/B2 и K2/B3 не является
условием независимого boot и не заменяется broad grants.

## 6. Конечные artifacts

Подробный dependency/build design: `A2-artifact-draft.md` (отдельный автор).
Обязательный общий интерфейс: input immutable revision + owner + accepted
composition; output final positive inventory/package graph/autoload digests
для §1. Общая база содержит PHP/extensions и допустимые technical dependencies,
но не слой всего `Modules`, foreign business vendor или исходный monolith.
Final image начинается с technical runtime; COPY только подготовленного
owner artifact. Удаление чужого source следующим layer не удовлетворяет V1.

Composer root/lock/install metadata/classmap/PSR-4/files/InstalledVersions
пересобираются согласованно по dependency graph, включая replace/provide.
Installed Composer source показывает, что один `dump-autoload` не обновляет
`installed.php`: artifact lane должен сначала записать согласованный
InstalledFilesystemRepository с project root context, затем autoload. Matcher
учитывает Laravel `replace illuminate/*` и AzGuard dev-main branch alias.
Нельзя удалить vendor directories и оставить их autoload metadata. Нельзя
оставить foreign modules через fallback PSR-4, абсолютные paths или symlinks.
Dev tools не входят в production artifacts. Carbon/Termwind providers
принимаются явно; Chatom только community; AzGuard только audited consumers
identity/school/government. Package aliases также закрыты.

Существующий `docker/build-application.py` читает `../packages` по умолчанию;
**не запускать этот fallback** в текущем scope. Source inputs пакетов должны
быть audited copies/archives внутри Edufy с точными provenance/hash. Если их
нельзя доказать, это blocker конкретного artifact build, не разрешение читать
Insiders/другие репозитории или незаметно обновлять lock.

## 7. Проверки и acceptance A2

Предлагаемые interfaces проверочных команд (должны быть реализованы batches;
эти команды при design не запускались):

Toolchain receipt обязателен: host имеет PHP 8.4.1/Composer 2.8.3;
canonical A1 baseline использовал уже существующий image `edufy/dev:p24-check`
с PHP 8.5.8/Laravel 13.31.0. A2 PHP boot/package projection/platform checks
выполняются в выбранном совместимом immutable toolchain (можно этот image
после проверки digest), без соседних project sources и без запуска dev DB.
Receipt фиксирует фактические versions/image digest; host syntax inspection
не подменяет runtime matrix. Pure Python compiler не требует Laravel boot.

```sh
python3 scripts/hybrid/catalog.py --check
python3 scripts/hybrid/verify-composition.py --static
python3 scripts/hybrid/artifacts.py prepare --runtime school --revision <full-commit> --package-inputs <accepted-inputs> --output <isolated-root>/school
python3 scripts/hybrid/verify-composition.py --all --cold --cached --artifacts <isolated-root>
python3 scripts/hybrid/verify-composition.py --negatives --artifacts <isolated-root>
git diff --check
```

1. Ровно 56 declared pairs: 11×4 (school/government/academy/content/moderation/
   commerce/ai/identity/files/notifications/platform), community×5,
   public×3, learning×2, admin×2. Для каждой **отдельный PHP process** cold
   + cached (≥112 boot receipts); не менять runtime внутри одного Laravel
   process со static provider/global facade state.
2. Трассировать actual loaded/deferred providers, bindings+factories origin,
   routes/actions/middleware, actual console command loader, Schedule tasks,
   jobs+dispatch admissions, event listeners, Gate policies, morph map,
   реальные local FSM/lifecycle/settings/attachment registrations,
   migrator paths, package aliases и `get_declared_classes()/included_files`.
   Snapshot сравнивается с manifest после boot/console-kernel boot согласно
   role; expected arrays сами по себе не trace. Deferred provider probes
   отдельные без выполнения business/DB; unsafe services recorded unresolved
   с source evidence, а не объявляются executed.
3. Cold/cached normalized semantic traces равны, включая role-specific
   registrations; разница только cache receipt/timing. Config cache build
   для http доказывает отсутствие console owner commands/schedules leakage.
   Actual endpoint/command probes подтверждают role admission; community
   realtime capability может быть unavailable из-за package gap, но его
   process composition/entrypoint и отсутствие соседнего кода проверяются.
4. DB/Redis/соседи недоступны. Probe fail-fast connection/HTTP transport traps
   принадлежат test harness и только запрещают I/O, не возвращают fake data.
   Health liveness/local composition проходит; business readiness остаётся
   недоступной по manifest. Trace показывает ноль бизнес-запросов/dispatch.
5. Cache negatives: подмена каждого config/routes/events/services/packages
   payload исполняемым sentinel; wrong runtime/process/revision/composition;
   swapped whole directory/receipt, stale digest, missing receipt, traversal,
   foreign symlink, env cache override. Sentinel **не исполняется**, provider
   boot marker отсутствует. Также публичный maintenance PHP path проверяется
   до исполнения; cache build partial failure не публикует generation.
6. Final-artifact negatives в отдельном process: `class_exists` чужого User,
   File, provider/action false; `Composer\ClassLoader::findFile` false;
   прямой filesystem lookup отсутствует. Пакетные foreign classes/aliases
   аналогично; injection foreign provider/route/policy/morph/FSM/model in
   manifest отвергается. A2 проверяет materialized artifact trees/source
   inventory и source-free Docker ancestry/positive COPY contract; actual
   image layer inspection — D3, не объявлять его выполненным tree matrix.
   Kernel exact aliases не открывают весь Platform namespace.
7. Package tests: metadata extra с незаявленным provider/alias не activates;
   constructor/boot nested registrations outside allowlist fail; Composer hook
   без target fail до boot; target hook не читает global cached PHP. Отдельно
   проверяются Identity User без Chatom и community без Identity source.
8. Для всех 21 provider — actual invocation receipt и поимённые registrations,
   включая skeleton с ожидаемым пустым набором; source inventory находит 100%
   dispositions. Полные policy rules проверяются лишь там, где их поведение
   менялось; FK/DB интеграцию не имитировать урезанными чужими fixtures.

Финальный независимый reviewer сопоставляет implementation + source closure +
actual matrix. A2 закрывается только после исправлений, не по числу manifests.
Открытые B/C dependencies сохраняют unavailable и своих владельцев; A3 получает
принятые module/migration/package списки и не ждёт fake production adapters.

## Решения и оставшиеся риски для review

- Cached PHP нельзя проверять после Laravel config bootstrap; вмешательство
  в ProviderRepository/PackageManifest writers необходимо также для cold boot.
- Нельзя перепутать APP_PROCESS и runningInConsole: native cache commands
  используют console kernel при сборке HTTP composition. Нужны independent
  role admission и cache builder context.
- A1 десяти kernel candidates недостаточно для реальной owner регистрации;
  узкие registry extractions выше обязательны, blanket Platform move запрещён.
- Chatom DTO/Principal support требует installed-package contract proof;
  нельзя скрыть Eloquent requirement behind class alias. AzGuard owner panels
  и roles move требуют отдельного ownership review.
- Native cache writers/compiled views/maintenance и final image filesystem
  rights должны образовать согласованный протокол; JSON hash receipt не
  защищает от произвольной записи тем же OS owner и не заявляется sandbox.
- Семь отсутствующих ecosystem packages блокируют бизнес-возможности,
  а не разрешают фейковую замену или необъявленное исключение из matrix.
- Точное множество дополнительных generic registrar files и exported types
  замораживается после dependency check A2.2; любое расширение видно в manifest
  и independently reviewed до final artifact acceptance.
