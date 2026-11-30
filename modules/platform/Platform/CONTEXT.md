# Platform — паспорт модуля

**Registry:** `Platform` · `platform` · `Platform\` · `modules/platform/Platform/src/`

**Registry dependencies:** —

## Purpose

Shared kernel Edufy: tenant context, settings inheritance, audit, lifecycle,
transactional domain events and the state-machine adapter shared by product modules.

Этот словарь уточняет настройки Edufy из `docs/architecture/data/platform.md`.

## Ubiquitous language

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

## Owner

`platform` — platform-control

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Active scope is an explicit tenant key. A null id is not platform access, and foreign-school access fails closed.
- Outbox delivery is at-least-once; consumers deduplicate through the inbox.
- Settings floors and retention floors cannot be weakened by narrower scopes.

## Owned data

Owns `set_*`, `audit_log`, `domain_event_outbox`, `domain_event_inbox`,
`retention_partition_steps`, `erasure_requests` and `retention_policy_intents` as declared by the registry.

Таблицы (owns_tables карточки модуля): `audit_log`, `audit_projection`, `audit_projection_cursor`, `domain_event_inbox`, `domain_event_outbox`, `erasure_requests`, `lifecycle_acknowledgements`, `lifecycle_commands`, `lifecycle_directory_entries`, `lifecycle_operations`, `lifecycle_subject_evidence`, `platform_wire_commands`, `retention_partition_steps`, `retention_policy_intents`, `set_definitions`, `set_scope_levels`, `set_values`, `transcript_cleanup_grants`.

<!-- generated:contracts -->
## Public commands

- `platform.lifecycle.ack`
- `platform.lifecycle.submit`
- `platform.policy_intents.acquire`

## Public queries

- `platform.audit_read_feed.for_action`
- `platform.erasure_review_source.requests`
- `platform.lifecycle.status`
- `platform.lifecycle_school_directory.read`
- `platform.policy_intents.read`
- `platform.scope_level_registry.active_levels_for`
- `platform.settings.snapshot`
- `platform.settings.snapshot_v2`
- `platform.subject_erasure.authorize`
- `platform.tenants.read`
- `platform.transcript_cleanup.authorize`

## Published events

- `platform.settings.snapshot_changed`

## Consumed contracts

- `school.tenants.census` (`school`): `Platform\Contracts\SchoolTenantCensus::collect`
- `school.tenants.census` (`school`): `Platform\Contracts\SchoolTenantCensus::revalidate`
<!-- /generated:contracts -->

**Зависимости.** Platform is the root of the registry DAG and owns the `statecraft` package adapter.
Product modules may depend on its Contracts; Platform must not import product internals.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** Каталог находится в `config/settings.php`; контракт потребителя — `SettingsPort`, контракт
регистрации владельцев носителей — `SettingsScopeRegistrar`. `set_values` хранит полиморфные
переопределения; синхронизация каталога атомарна и проверяет совместимость сохранённых значений.
Использование и границы: [Каталоги настроек платформы](../../../docs/architecture/data/platform.md).

Public surface: `modules/platform/Platform/src/Contracts/`; key ports include `TenantContext`,
`EventBus`, `SettingsPort`, `AuditPort`, `DataLifecycleRegistry` and `StateMachinePort`.

**Точки входа.** `modules/platform/Platform/src/PlatformServiceProvider.php`, registered event relay/listeners,
settings catalog synchronization and lifecycle registries.

## Tests

Run `tools/bin/suite platform Platform <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Platform --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: module registry, tenancy, settings catalog (`set_values`), data lifecycle (`lifecycle_*`), audit projection (`audit_projection*`), and owner-local wire command registry (`platform_wire_commands`, 7-day minimum retention).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
