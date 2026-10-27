# Platform — паспорт модуля

**Registry:** `Platform` · `platform` · `Platform\` · `modules/platform/Platform/src/`

**Registry dependencies:** —

## Назначение

Shared kernel Edufy: tenant context, settings inheritance, audit, lifecycle,
transactional domain events and the state-machine adapter shared by product modules.

Этот словарь уточняет настройки Edufy из `docs/03_Dev/design/03_GLOSSARY.md`.

## Термины

**Определение настройки (SettingDefinition)**: описание одной поведенческой настройки: её смысл, формат, значение по умолчанию и допустимые области применения.
_Не использовать_: политика как общий синоним настройки.

**Переопределение настройки (SettingOverride)**: явно заданное значение одной настройки для конкретной страны, области, школы или другой допустимой области применения.
_Не использовать_: дефолт для значения, заданного конкретной школой.

**Область настройки (SettingScope)**: территория, организация или участник, для которых действует переопределение.
_Не использовать_: школьный контекст как синоним любой области настройки.

**Действующее значение (EffectiveSetting)**: значение, выбранное для конкретного случая с учётом наследования и обязательных ограничений.
_Не использовать_: исходное значение для результата после применения ограничений.

**Минимальный срок хранения (RetentionFloor)**: обязательная нижняя граница срока хранения для соответствующего контура данных. Может распространяться на платформу целиком или на определённую территорию.
_Не использовать_: дефолт хранения как синоним обязательного минимума.

**Полное переопределение**: замена значения целиком, включая структурированное значение. Пропущенные части не наследуются из более общего значения.
_Не использовать_: частичная правка для такого переопределения.

## Данные

Owns `set_*`, `audit_log`, `domain_event_outbox`, `domain_event_inbox`,
`retention_partition_steps`, `erasure_requests` and `retention_policy_intents` as declared by the registry.

## Публичные порты

Каталог находится в `config/settings.php`; контракт потребителя — `SettingsPort`, контракт
регистрации владельцев носителей — `SettingsScopeRegistrar`. `set_values` хранит полиморфные
переопределения; синхронизация каталога атомарна и проверяет совместимость сохранённых значений.
Использование и границы: [Settings.md](../../docs/03_Dev/Settings.md).

Public surface: `modules/platform/Platform/src/Contracts/`; key ports include `TenantContext`,
`EventBus`, `SettingsPort`, `AuditPort`, `DataLifecycleRegistry` and `StateMachinePort`.

## Зависимости

Platform is the root of the registry DAG and owns the `statecraft` package adapter.
Product modules may depend on its Contracts; Platform must not import product internals.

## Инварианты

- Active scope is an explicit tenant key. A null id is not platform access, and foreign-school access fails closed.
- Outbox delivery is at-least-once; consumers deduplicate through the inbox.
- Settings floors and retention floors cannot be weakened by narrower scopes.

## Точки входа

`modules/platform/Platform/src/PlatformServiceProvider.php`, registered event relay/listeners,
settings catalog synchronization and lifecycle registries.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Platform`. Cross-cutting tests explicitly
owned by Platform cover registry, tenancy, lifecycle and test tooling; global gates remain
in the Arch/installation suites and are not duplicated into this manifest.

Current wire command handlers use an owner-local PostgreSQL registry. Current authorization precedes the command lock; local SQL effects, response validation and retained outcome commit together. Delivery/lifecycle workers perform their separate work outside this HTTP transaction. Runtime tests cover a new kernel/connection, body conflict, receipt write rollback and lost commit acknowledgement. The 7-day contract minimum is retained; used custody refuses destructive downgrade. This does not certify external provider acceptance or new end-user authority.
