---
parent: "[[Edufy]]"
type: index
tags: [edufy, ai]
created: 2026-05-30
updated: 2026-11-09
---

# 🤖 05_AI — AI Context, Architecture Map & Agent Guidelines

> [!note] Назначение
> Каноническая точка входа для ИИ-агентов в монорепозитории Edufy (`ADR-006`, `ADR-007`, `ADR-008`).
> Общие правила агентов редактируются в `.ai/guidelines/agent-entrypoint.md` с последующей генерацией `AGENTS.md` и `CLAUDE.md` через `bash scripts/build-agent-docs.sh`.

## 1. Топология монорепозитория (14 сервисов, 21 модуль)

Каждый из 14 сервисов имеет собственное приложение Laravel в `apps/<service>/` (`composer.json`, `composer.lock`, `bootstrap/`, `config/`, `service.json`); 12 сервисов-владельцев (`kind: owner`) имеют выделенную схему и роли PostgreSQL 16 (`<schema>_owner`, `<schema>_migrator`, `<schema>_maintenance`, `<schema>_runtime`), а 2 edge-сервиса BFF (`admin`, `student`, `kind: bff`) являются schema-less (`db.schema: null`, `modules: []`, без прямого SQL). Доменная логика изолирована в 21 модуле `modules/<service>/<Module>/`.

| Сервис (`apps/<service>`) | Тип | Схема БД | Модули (`modules/<service>/<Module>`) | Интегрированные пакеты экосистемы |
|:---|:---|:---|:---|:---|
| `identity` | owner | `identity` | `Identity` | `AzGuard` (`azguard-private`) |
| `platform` | owner | `platform` | `Platform` | `AzGuard` |
| `school` | owner | `school` | `SchoolOrg`, `Contingent`, `Timetable`, `Journal`, `Clubs`, `Analytics` | — |
| `content` | owner | `content` | `Library`, `Tutoring`, `ContentStudio` | `KnowKit` |
| `ai` | owner | `ai` | `AiCore` | `AgenTools`, `Loqum`, `KnowKit` |
| `commerce` | owner | `commerce` | `Billing`, `Marketplace` | `Billium` |
| `community` | owner | `community` | `Social`, `Messenger` | `Chatom` (`909d11e1`), `ModKit` (`SocKit` — `not_yet_required`) |
| `files` | owner | `files` | `Files` | `Vaulter` (`03dce04b`) |
| `government` | owner | `government` | `Government` | — |
| `moderation` | owner | `moderation` | `Moderation` | `ModKit` |
| `notifications` | owner | `notifications` | `Notifications` | — |
| `public` | owner | `public_portal` | `Showcase` | — |
| `admin` | bff | — | — | — |
| `student` | bff | — | — | — |

## 2. Основные команды разработки и верификации (`tools/bin/*`)

- **Контекст модуля (9 файлов в `.context/<Module>/`)**:
  `php tools/bin/context-pack <Module>`
- **Запуск тестов одного модуля (Docker PHP 8.5 + изолированный PostgreSQL 16)**:
  `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]`
- **Пакетный запуск серии модульных проверок на одном проекте Compose/PG**:
  `tools/bin/suite --batch <path/to/tuples.json>`
- **Проверка impact-графа изменений**:
  `php tools/bin/impact <base-SHA> [--shadow --scope=task|pr|qualification]`
- **Проверка архитектуры, манифестов и паспортов модулей (`W1`–`W11`)**:
  `php tools/bin/workspace check` (обновление сгенерированных карточек: `php tools/bin/workspace manifest --write`)
- **Проверка межсервисных HTTP/Event контрактов и контрактных дублей**:
  `php tools/bin/contracts check` · `php tools/bin/contracts doubles` · `php tools/bin/contracts export --check`
- **Статический анализ слоёв и архитектурных инвариантов**:
  `php tools/tests/static-arch/run.php` · `php tools/tests/target-architecture.php` · `tools/bin/isolation <service>`
- **Полный квалификационный гейт**:
  `bash tools/bin/gate [<base-SHA>] [--full]`

## 3. Руководства и карты доменных предикатов

- [Субагенты и workflow в Edufy](guidelines/subagents-and-workflows.md)
- [Стратегия тестирования](../03_Dev/Test_Strategy.md)
- [Целевая архитектура (20_TARGET_ARCHITECTURE.md)](../03_Dev/design/20_TARGET_ARCHITECTURE.md)
- [Контракты состояний AI-экосистемы (21_AI_ECOSYSTEM_STATE_CONTRACTS.md)](../03_Dev/design/21_AI_ECOSYSTEM_STATE_CONTRACTS.md)
- [Готовность пакетов экосистемы](../03_Dev/integrations/ecosystem-package-readiness.md)

### Domain assertion and predicate maps

- [homework-owner-boundary-assertions.json](homework-owner-boundary-assertions.json) · [map](homework-owner-boundary-assertion-map.md)
- [homework-acceptance-predicates.json](homework-acceptance-predicates.json) · [doc](homework-acceptance-predicates.md)
- [interactive-acceptance-predicates.md](interactive-acceptance-predicates.md)
- [interactive-retention-assertions.json](interactive-retention-assertions.json) · [map](interactive-retention-assertion-map.md)
- [knowledge-map-material-binding-assertions.json](knowledge-map-material-binding-assertions.json) · [map](knowledge-map-material-binding-assertion-map.md)
- [paid-admission-policy-metrics.md](paid-admission-policy-metrics.md) · [paid-settlement-invariant-assertion-map.md](paid-settlement-invariant-assertion-map.md)
- [personal-data-review-assertions.json](personal-data-review-assertions.json) · [map](personal-data-review-assertion-map.md)
- [crisis-delivery-predicates.json](crisis-delivery-predicates.json) · [doc](crisis-delivery-predicates.md)
