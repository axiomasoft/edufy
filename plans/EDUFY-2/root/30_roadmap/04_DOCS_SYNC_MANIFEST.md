---
tags: [edufy, roadmap, docs-sync, plan-artifact]
created: 2026-07-08
status: done
---

# 04_DOCS_SYNC_MANIFEST — Перенос дизайн-канона vault → репо (P8.3)

> Манифест механического переноса (Sonnet/medium, чисто механическая работа
> по зафиксированной mapping-таблице EDUFY P8.3, 2026-07-08). Источники —
> `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/*.md` + `30_roadmap/01_IMPL_ROADMAP.md`. Цель —
> `~/projects/edufy/docs/**`. Формулировки перенесены как есть (v2 главнее
> по определению задачи), без переосмысления/редактирования контента.

| Источник | Репо-цель | Режим | Статус | Заметка |
|:--|:--|:--|:--|:--|
| `10_design/01_CONCEPT.md` | `docs/01_Business/Концепция и продукт.md` | full-replace | done | Frontmatter сохранён (parent/type/tags/created), `updated: 2026-07-08` + `v2` в tags. Полный content-пивот v1→v2 (репетитор → школьная ОС) — ожидаемый по mapping-таблице, не конфликт. |
| `10_design/02_DATA_MODEL.md` | `docs/03_Dev/Database_Schema (Edufy).md` | full-replace | done | **[FLAG закрыт P6.1/P6.4, 2026-07-11]** — v1-файл нёс конкретный SQL DDL (`CREATE TABLE ...`) для всех as-is + v1/v2-справочных таблиц; v2-источник (full-replace 2026-07-08) трактовал as-is-таблицы абстрактно («As-is реестр», §1 — только имена/роль, без DDL). Деферред закрыт волной EDUFY-2 P6.1 (коммит `fd8f607` репо edufy, 2026-07-11): §1 реструктурирован из ролевого списка в полный столбцовый справочник data-schema — все 56 таблиц `Schema::create` (56 секций `####`, 0 расхождений со списочной сверкой) со всеми колонками/типами/FK/unique/индексами и происхождением (файл миграции). Конкретный буквальный SQL DDL (`CREATE TABLE`) по-прежнему не воспроизведён построчно (документ несёт data-schema табличный формат, не SQL) — источник буквального DDL остаётся сам код миграций репозитория; это сознательное решение формата (P6.1 Implementation Rules), не деферред. |
| `10_design/03_GLOSSARY.md` | `docs/02_Workflow/Glossary.md` + `docs/03_Dev/Glossary.md` | full-replace (оба) | done | Идентичный v2-контент в обоих файлах (по mapping-таблице). v1-глоссарии (предметный/кодовый, раздельные) — в git-истории. |
| `10_design/04_ACCESS_MODEL.md` | `docs/03_Dev/Security_Design.md` | append-v2 | done | Секция «## Роли и доступ v2» добавлена в конец, §1–§8 v1 (data-классификация/threat-model/OWASP) не тронуты. |
| `10_design/05_CAPABILITY_MAP.md` | `docs/03_Dev/BRD (Edufy).md` (append) + `docs/03_Dev/PRD.md` (append-ссылка) | append-v2 (оба) | done | BRD: секция «## Функциональная карта v2» (M1–M13, MoSCoW). PRD: короткая секция-ссылка §10 (2 абзаца), полная карта не продублирована. |
| `10_design/07_AI_AGENTS_REGISTRY.md` + `08_AI_AGENT_LAYER.md` + `09_VOICE_LOOP.md` + `10_AI_DATA_CONTRACT.md` | `docs/03_Dev/Agent_Design.md` | full-replace | done | Консолидировано 4 разделами («Реестр агентов» / «Агентный слой» / «Voice loop» / «AI Data Contract»). v1-контент (FSM единственного репетиторского агента, tool registry, loop budget) — в git-истории; репетитор теперь один из 8 агентов реестра (`tutor`). |
| `10_design/11_EVAL_SAFETY.md` | `docs/03_Dev/Eval_Design.md` | full-replace | done | v1 eval-дизайн (единый агент-репетитор, L1–L4, LLM-judge) заменён на v2 eval-набор по 8 агентам + guardrails детей + роли кризис-уведомления + пресет prescreen-порогов. Источник явно пометил `[as-is не читан]` для v1-файла в момент авторинга (2026-07-08) — примечание перенесено §7 п.5 как контекст, расхождение снято самим фактом full-replace. |
| `10_design/12_MONETIZATION.md` | `docs/01_Business/Монетизация.md` | full-replace | done | v1 B2C/B2B-тарифы репетиторского продукта заменены на v2 hybrid platform/AI-split грид (Pilot/School/Enterprise + AI-кредиты + entitlements + видео-монетизация §6). v1-числа (990/1990/3490/4990 ₽, Pilot 800/School 650/Enterprise 500) сохранены ссылками «Монетизация.md v1 §X» внутри текста (as-is B2C-бандл и as-is B2B per-seat явно не пересматриваются v2-текстом, только упомянуты как база расчёта) — не конфликт, а сознательное наследование по дизайну источника. |
| `10_design/13_KNOWLEDGE_BASE.md` + `14_CONTENT_PIPELINE.md` + `15_REALTIME_TUTOR.md` | `docs/03_Dev/Content_Engine.md` (новый) | new-file | done | Создан с нуля, консолидация 3 разделами («База знаний» / «Пайплайн контента» / «Real-time tutor»). Frontmatter по образцу соседних `docs/03_Dev/*.md` (parent/type/tags/created:2026-07-08/updated:2026-07-08). Добавлен в `docs/03_Dev/_index.md`. |
| `30_roadmap/01_IMPL_ROADMAP.md` | `docs/02_Workflow/MVP и Roadmap.md` | full-replace | done | v1 фазы (Фаза 0-Концепт/Фаза 1-MVP 8 недель/Фаза 2-Пилот/Фаза 3-Масштабирование, репетиторский продукт) заменены на v2 фазы Ф1(MVP)/Ф2(v1)/Ф3(v2)/Ф4(Backlog) с волнами миграций W1–W11 и регуляторными гейтами G1–G8. v1-план — в git-истории. |
| `10_design/06_SCHEMA_CROSSCHECK.md` | — | не синкается | done | Внутренняя верификация программы (сверка доменных проходов P3 между собой) — не часть внешнего дизайн-канона, явно исключена из mapping-таблицы задачи. |

## Итог

10 из 11 пунктов синхронизированы (1 сознательно пропущен по mapping-таблице).
1 `[FLAG]` был открыт — потеря конкретного SQL DDL as-is-контура в
`Database_Schema (Edufy).md` при full-replace (см. таблицу, пункт 2), прямое
следствие того, что v2-источник (`02_DATA_MODEL.md`) описывал as-is таблицы
абстрактно (реестр §1), а не буквальным DDL. **Закрыт волной EDUFY-2, P6.1
(коммит `fd8f607` репо edufy) + подтверждён сводом P6.4
(`05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P6-coverage-review.md`), 2026-07-11**: §1 реструктурирован
в полный столбцовый data-schema-справочник (56/56 таблиц, все колонки/FK/unique/
индексы/происхождение) — деферред «DDL-справочник as-is» из плана EDUFY снят.
Буквальный SQL DDL (`CREATE TABLE ...`) как формат сознательно не воспроизведён
(документ несёт data-schema табличную нотацию, не SQL); источником буквального
DDL остаётся код миграций репозитория — это решение формата, зафиксированное в
P6.1 Implementation Rules, не открытая незакрытость.

Дополнительно обновлён `docs/03_Dev/_index.md` (добавлена строка
`Content_Engine.md`, уточнены описания `Agent_Design.md`/`Database_Schema
(Edufy).md` под v2-контент). `docs/01_Business/_index.md` и
`docs/02_Workflow/_index.md` уже содержали нужные строки (Концепция и
продукт / Монетизация / MVP и Roadmap) — правок не потребовалось.

## Дополнения волны EDUFY-2 (синк при закрытии волны, P7/plan-close)

| Источник | Репо-цель | Режим | Статус | Заметка |
|:--|:--|:--|:--|:--|
| `10_design/adr/ADR-mega-portal-architecture.md` | `docs/03_Dev/ADR/ADR-XXX_mega_portal_architecture.md` | new-file | pending | Выход P5.3 (D15). **Номер при синке** — следующий свободный в `docs/03_Dev/ADR/` (на 2026-07-11 заняты ADR-001..003, кандидат — ADR-004; перепроверить фактическую нумерацию в момент переноса). Обновить `docs/03_Dev/_index.md` и wiki-ссылку «Связано» в ADR-001 при необходимости. |
