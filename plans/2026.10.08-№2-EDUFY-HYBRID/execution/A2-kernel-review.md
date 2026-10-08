# A2 kernel — независимое implementation review

Дата: 2026-10-08. **Verdict: accepted после исправлений K1–K3** для
ограниченного kernel source review. Target/runtime acceptance ещё впереди.
Reviewer не меняет implementation. Граница review: `packages/kernel/src`,
точные Platform contract moves, делегирование lifecycle/settings и связанные
изменения Platform provider/PersonalDataCatalog. Это не acceptance всего A2.

Прочитаны принятые Freeze 1 / A2 detail и текущие source. Read-only сравнение
`kernel.json` с filesystem и `git show HEAD:<original_source>` установило:
42 kernel files = 33 physical old-file moves + 9 новых registrar/provider
files. У 29 moves bytes сохранены; изменены четыре existing registry класса
для admission/snapshot. Старые 33 реализации удалены. Source hash refresh
после текущих исправлений ещё требуется; concurrent author edits не считаются
ошибкой готового artifact. SettingsPort/RetentionDays перенесены отдельно в
точные Platform-owned contract exports, не в kernel business implementation.

## Итоговое повторное review

K1–K3 закрыты по последнему source и прочитанным regression probes.
LocalLifecycleRegistry фиксирует только generic order evidence
`policies_present_at_registration`; retained business decision остаётся в
Platform RegistryImpl. Обе последовательности на одной модели проверяются
через legacy facade и новый registrar: erasure-first сохраняет retain,
policy-first сохраняет explicit policy. Результат не зависит от момента
первого read или выбранного регистрационного API.

Добавлен pure Container probe настоящего KernelServiceProvider с
RuntimeSelection/CompositionManifest/RegistrationScope: проверяет exact
provider/callback positive path, scope/provider/unknown declaration/foreign
ORM negatives и canonical source inventory class admission. Это fixture
receipt, не boot конечного runtime artifact. Root сообщил 134 PASS на host
PHP 8.4.1; reviewer запуск не выполнял и target PHP receipt ещё не видел.
Manifest source hashes после author fixes должны быть освежены и проверены
перед artifact export. Эти оставшиеся интеграционные gates не выдаются за
выполненные данным source review.

История промежуточного повторного review:

K1/K2 исправлены по текущему source. Class admission теперь проверяет
selected owner/package, existence и canonical file в artifact inventory;
lifecycle/reader registrars проверяют Model/port subtypes без constructors.
Settings/attachment registrars требуют exact record admission, текущий
provider scope и сверку набора callback path/line/hash до изменения maps.
FSM snapshot содержит все четыре carrier callbacks. Новые source probes
используют реальные RetentionPolicy/ErasureHandler, wrong/missing type
negatives и lazy carrier descriptors.

Главный случай K3 исправлен: read-side RegistryImpl использует basis из
shared declarations и перечисляет basis-only models. Осталась проверка
приоритета одной модели: через прежний facade последовательность
`registerErasure(M, basis) -> register(M, Policy)` оставляет retained policy;
через новый registrar до первого read текущий код выбирает Policy. Нельзя
молча менять precedence в зависимости от регистрационного API. Нужны
согласованная семантика и regression обеих последовательностей на **одной**
модели; текущий explicit-policy probe использует другую модель.

Root сообщил 124 PASS на host PHP 8.4.1. Reviewer этот запуск не выполнял;
исходник tests прочитан. Test callbacks admission инжектированы и пока не
проверяют реальную KernelServiceProvider wiring; её source record/provider/
hash/canonical-file ветки требуют отдельного pure Container probe либо
явного final A2 integration gate. Target PHP receipt также остаётся отдельным.

## Findings первого diff

### K1 — P2, blocking slice acceptance: неполный owner/type admission

`LocalAttachmentRegistry::register()` проверяет лишь непустой тип и duplicate;
`LocalSettingsScopeRegistry` — лишь непустой level и duplicate. Их kernel
bindings не получают owner/record policy. Foreign attachment FQN либо
незаявленный settings callback поэтому принимается как готовая регистрация.
`LocalLifecycleRegistry` и `LocalRetentionReaderRegistry` проверяют class
через `$allowsClass`, но kernel provider определяет его через namespace;
нет declaration subtype checks для Model/RetentionPolicy/ErasureHandler/
RetentionHoldReader. Несуществующий local FQN и существующий неправильный
local class проходят; ошибка появляется лишь при последующем исполнении.

Это конкретный разрыв composition gate и Freeze 1, а не оценка kernel как
sandbox. Во время первичного чтения `test-kernel.php` использовал пустые
`Policy {}`/`Handler {}` как успешные lifecycle declarations — такой probe
не доказывает required type invariant.

Исправление: проверять exact approved owner registration/callback provenance
для scalar settings/attachment records и существование/subtype class
targets без создания объектов. Для непохожих на FQN attachment keys нужен
exact record ownership, не выдуманный namespace. Недопустимый local type,
unknown/missing target, foreign record/callback отклоняются до изменения
map. Valid probes implement настоящие interfaces; callback/model constructor
sentinels подтверждают ленивую проверку. Не надо выполнять purge/erase/hold
lookup ради доказательства subtype.

### K2 — P2: FSM trace теряет callbacks NamedStateCarrier

`StateMachineRegistry::snapshot()` записывает только `carrier_fields`.
Callbacks `read`, `changes`, `verify`, `successorId` отсутствуют, хотя
NamedStateCarrier определяет через них реальное чтение/изменение/проверку
state. Два разных carrier registrations могут дать одинаковый proof.
Например, Contingent promotion carrier передаёт реальные методы
`PromotionState`; одни поля не описывают эту регистрацию.

Исправление: включить все nullable callback descriptors path/line и признак
`execution_resolved=false` наравне с transition callbacks; сохранить
отсутствие model construction/closure execution. Проверка должна различать
два carrier callbacks с одинаковыми fields и доказывать ноль эффектов.

### K3 — P2: retention basis не доходит через новый registrar до RegistryImpl

Новый `LifecycleRegistrar` alias пишет в общий `LocalLifecycleRegistry`.
`RegistryImpl` читает его policy/erasure maps, но создаёт `$retained` только
в собственном `registerErasure()`. Если valid erasure declaration с
retentionBasis записан через новый public registrar, то
`RegistryImpl::policyFor(model)` выдаёт Missing retention policy, а
`policies()` модель не перечисляет. Значение basis есть в shared descriptor,
но execution facade его не использует.

Исправление: восстанавливать retained policy и enumeration из shared
declarations на Platform read/execution стороне, не переносить бизнес-решение
`RetainPersonalDataPolicy` в kernel. Проверка регистрирует declaration через
LocalLifecycleRegistry, затем обращается к RegistryImpl policyFor/policies;
должны сохраняться basis, identity-last erasure behavior и приоритет
существующей explicit policy/порядка регистрации.

## Подтверждённые стороны и пределы

- Physical moves сохраняют единственную canonical реализацию; foreign
  product models/repositories/providers в новый kernel не перенесены.
- Existing TenantContextResolver — local scoped state carrier, не auth
  authority. Generic write-owner/exemption/personal-data registries не делают
  собственный DB/network/file I/O. Exemption execution может вызывать owner
  callback с I/O; snapshot его не исполняет.
- FSM registration по-прежнему проверяет реальную Model/HasStateMachine
  declaration, хранит настоящие NamedTransition, проверяет duplicates/type
  edges и не строит модели в snapshot. `NamedStateMachine::class` в SQL guard
  остаётся inert backtrace marker, не загрузкой execution engine.
- LocalLifecycleRegistry валидирует полный набор erasure models перед
  изменением map; ошибка в конце набора не оставляет частичную регистрацию.
- Локальные snapshots callbacks используют ReflectionFunction без вызова
  closures; LocalRetentionReaderRegistry проверяет factory result только
  при явном resolve. Global retention reason priority/tenant traversal/
  identity-last orchestration остаются в Platform.
- SettingsScopeRegistry сохраняет chain/authorization/SQL-lock правила,
  делегируя maps. Эти policy checks должны оставаться достижимыми после
  kernel registrar admission; kernel не должен принимать hidden override
  встроенных school/platform правил через direct map registrations.
- PersonalDataCatalog читает owner model list вместо полного directory
  scan; Platform event reader ограничен своими modules. Эти read-side
  изменения требуют согласования с compiled composition shape и final
  artifact integration; здесь их runtime behavior не объявлено проверенным.

Проверены только исходники, manifests, hashes и diff. Reviewer не запускал
Laravel/Application boot, Composer, тесты, DB/контейнеры/ресурсы. Прочитан
author `scripts/hybrid/test-kernel.php`; результат его запуска не присвоен.
Изменён только этот review artifact. Root продолжает implementation fixes,
compiler/source manifests и meaningful in-memory tests; независимое повторное
review будет учитывать итоговый diff и реально предоставленные receipts.
