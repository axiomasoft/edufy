---
parent: "[[Edufy]]"
type: adr
tags: [edufy, adr, architecture, services, postgresql]
created: 2026-10-08
status: accepted-partially-superseded
superseded-in-part-by: ADR-006
---

> **2026-10-09:** механизм композиции и сборки (один Laravel root, APP_RUNTIME,
> вывод состава artifact из общего checkout) заменён
> [ADR-006](ADR-006_apps_per_service_monorepo.md). Данные, протоколы, K1/K2,
> карта владельцев и требования к проверкам ниже сохраняются.

# ADR-005: самостоятельные контуры в monorepo с общей PostgreSQL

Решение принято владельцем; текущая структура закреплена в
[ADR-006](ADR-006_apps_per_service_monorepo.md) и
[стандарте монорепозитория](../Service_Monorepo_Standard.md).
Принятие ADR не означает готовность сервисов: нужны независимые проверки
изоляции, совместимости и исходных бизнес-критериев.

Проект ещё не запущен. Все 21 существующий модуль сохраняют границы
`Modules/<Domain>/`, собственные правила и локальные контракты. Они
распределяются между 14 владельцами состояния и отдельным admin BFF.
Сервис является единицей запуска, прав БД и совместимого релиза; модуль —
единицей ответственности разработчика и изолированного application теста.

Runtime выбирает один manifest через обязательные APP_RUNTIME/APP_PROCESS.
Конечный artifact содержит код владельца, закрытый технический kernel,
разрешённые contracts/packages. Общая сборочная основа используется для
всех artifacts. Providers, packages, handlers, policies, routes, commands,
FSM/morph/lifecycle/settings и cache identity проверяются по составу.
Кеш runtime/process/revision/composition проверяется до cached PHP.

Одна PostgreSQL 16 содержит owner schemas. Runtime LOGIN отделён от owner,
migrator и maintenance credentials, не имеет DDL или чужих SELECT/DML.
Локальные FK внутри сервиса сохраняются; внешние ссылки обслуживаются
API/events и owner lifecycle. Все объекты, включая root/package state,
partition maintenance и технический transport, получают поимённого владельца.
Admin не получает бизнес-таблицы владельцев.

Межсервисные команды используют versioned API/events. Бизнес-правило имеет
одного владельца. Identity выдаёт Principal и владеет canonical-reference
capability K1; Files владеет versioned binding capability K2. Эти два узких
SQL протокола необходимы строгим транзакционным инвариантам и не дают общих
прав на чужие таблицы. Транспорт имеет отдельные role-bound append/claim/ack
функции, собственные outbox/inbox/audit каждого владельца и независимые
delivery состояния потребителей. External effects имеют idempotency либо
durable unknown-outcome recovery.

Unit/application проверки одного модуля не подменяют PostgreSQL доказательства
связанных данных: для них используется необходимая настоящая схема owning
service с включёнными FK. Контракты проверяются через настоящие adapters
и owner handlers по версиям; skeleton и pending capabilities остаются явными.

Независимые релизы ограничены совместимостью contracts и общей схемы.
PostgreSQL availability, ресурсы, DDL и восстановление координируются для
всех владельцев. Раздельный restart не даёт независимый PITR отдельной schema.
До допуска проверяются mixed versions, rollback кода, connection budgets,
отказы, replay/reconciliation и чистая установка.

ADR-001 заменяется в части одного монолитного deployment и обязательного
общего runtime; выбранные PHP/Laravel/PostgreSQL сохраняются. ADR-004
сохраняет папочную конвенцию и доменные слои, а topology, source registry,
межсервисный transport и runtime isolation определяются этим решением.
Отдельного University и новых бизнес-сценариев skeleton модулей не вводится.

Источники требований: план №2, boundaries/contracts и поправки V1–V7.
Их реализация отслеживается независимо по structure/behavior/release.
