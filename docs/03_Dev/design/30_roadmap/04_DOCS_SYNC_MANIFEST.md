---
tags: [edufy, roadmap, docs-sync, plan-artifact]
created: 2026-07-08
status: done
moved-from: plans/EDUFY-2/root/30_roadmap/04_DOCS_SYNC_MANIFEST.md
---

# 04_DOCS_SYNC_MANIFEST — Перенос дизайн-канона vault → репо (P8.3)

> Манифест механического переноса (Sonnet/medium, чисто механическая работа
> по зафиксированной mapping-таблице EDUFY P8.3, 2026-07-08). Источники —
> исторический vault [FSM-03_tutor-course-lifecycle.md](../processes/FSM-03_tutor-course-lifecycle.md) + `30_roadmap/01_IMPL_ROADMAP.md`. Постоянный канон — [design](../); историческая цель —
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
| `10_design/adr/ADR-mega-portal-architecture.md` | `docs/03_Dev/ADR/ADR-004_mega_portal_architecture.md` | new-file | done | Выход P5.3 (D15), синкнут P0.1 плана `2026.08.06-EDUFY-BUILD` (2026-08-07). Номер `004` — следующий свободный на момент переноса (`docs/03_Dev/ADR/` занимал ADR-001..003). `docs/03_Dev/_index.md` обновлён строкой ADR-004. |

## Синк P0.1 плана `2026.08.06-EDUFY-BUILD` — исчерпывающее зеркало `root/**` → `docs/03_Dev/design/**` (D183, 2026-08-07)

> Правило переноса — «зеркало поддерева», не построчная mapping-таблица выше (та описывает
> консолидацию 2026-07-08 в существующие docs-файлы). Цель — `docs/03_Dev/design/<путь без
> префикса 10_design/>`, для `30_roadmap/**` — `docs/03_Dev/design/30_roadmap/**`. Перенос
> побайтный (`cp -p`), сверка — `cmp` каждой пары, 0 расхождений. Ровно два исключения:
> `10_design/02_DATA_MODEL.md` (нормативный преемник уже в `docs/03_Dev/Database_Schema
> (Edufy).md`, полнее — P6.1) и `00_INVENTORY.md` (superseded D1). Frontmatter каждого
> перенесённого файла дополнен строкой `moved-from: plans/EDUFY-2/root/<путь>`.

| Источник (`plans/EDUFY-2/root/`) | Цель (`docs/03_Dev/design/`) | Режим | Статус |
|:--|:--|:--|:--|
| `00_VISION.md` | `00_VISION.md` | mirror | done |
| `10_design/01_CONCEPT.md` | `01_CONCEPT.md` | mirror | done |
| `10_design/02_DATA_MODEL.md` | — (исключение: преемник `Database_Schema (Edufy).md`) | excluded | done |
| `10_design/03_GLOSSARY.md` | `03_GLOSSARY.md` | mirror | done |
| `10_design/04_ACCESS_MODEL.md` | `04_ACCESS_MODEL.md` | mirror | done |
| `10_design/05_CAPABILITY_MAP.md` | `05_CAPABILITY_MAP.md` | mirror | done |
| `10_design/06_SCHEMA_CROSSCHECK.md` | `06_SCHEMA_CROSSCHECK.md` | mirror | done |
| `10_design/07_AI_AGENTS_REGISTRY.md` | `07_AI_AGENTS_REGISTRY.md` | mirror | done |
| `10_design/08_AI_AGENT_LAYER.md` | `08_AI_AGENT_LAYER.md` | mirror | done |
| `10_design/09_VOICE_LOOP.md` | `09_VOICE_LOOP.md` | mirror | done |
| `10_design/10_AI_DATA_CONTRACT.md` | `10_AI_DATA_CONTRACT.md` | mirror | done |
| `10_design/11_EVAL_SAFETY.md` | `11_EVAL_SAFETY.md` | mirror | done |
| `10_design/12_MONETIZATION.md` | `12_MONETIZATION.md` | mirror | done |
| `10_design/13_KNOWLEDGE_BASE.md` | `13_KNOWLEDGE_BASE.md` | mirror | done |
| `10_design/14_CONTENT_PIPELINE.md` | `14_CONTENT_PIPELINE.md` | mirror | done |
| `10_design/15_REALTIME_TUTOR.md` | `15_REALTIME_TUTOR.md` | mirror | done |
| `10_design/16_SOCKIT_CONSUMPTION.md` | `16_SOCKIT_CONSUMPTION.md` | mirror | done |
| `10_design/17_CHATOM_MESSENGER.md` | `17_CHATOM_MESSENGER.md` | mirror | done |
| `10_design/18_UGC_MODERATION.md` | `18_UGC_MODERATION.md` | mirror | done |
| `10_design/19_MODULE_MAP.md` | `19_MODULE_MAP.md` | mirror | done |
| `10_design/adr/ADR-mega-portal-architecture.md` | — (см. строку ADR-004 выше, `docs/03_Dev/ADR/`) | mirror | done |
| `10_design/domains/DP-01_identity-settings.md` | `domains/DP-01_identity-settings.md` | mirror | done |
| `10_design/domains/DP-02_org-schedule.md` | `domains/DP-02_org-schedule.md` | mirror | done |
| `10_design/domains/DP-03_journal.md` | `domains/DP-03_journal.md` | mirror | done |
| `10_design/domains/DP-04_messenger-moderation.md` | `domains/DP-04_messenger-moderation.md` | mirror | done |
| `10_design/domains/DP-05_social-showcase.md` | `domains/DP-05_social-showcase.md` | mirror | done |
| `10_design/domains/DP-06_ai-agents.md` | `domains/DP-06_ai-agents.md` | mirror | done |
| `10_design/domains/DP-07_billing-credits.md` | `domains/DP-07_billing-credits.md` | mirror | done |
| `10_design/domains/DP-08_cross-cutting.md` | `domains/DP-08_cross-cutting.md` | mirror | done |
| `10_design/domains/DP-09_multi-school-identity.md` | `domains/DP-09_multi-school-identity.md` | mirror | done |
| `10_design/domains/DP-10_ministry-contour.md` | `domains/DP-10_ministry-contour.md` | mirror | done |
| `10_design/domains/DP-11_sections.md` | `domains/DP-11_sections.md` | mirror | done |
| `10_design/domains/DP-12_transitions-data.md` | `domains/DP-12_transitions-data.md` | mirror | done |
| `10_design/domains/DP-13_tutor-marketplace.md` | `domains/DP-13_tutor-marketplace.md` | mirror | done |
| `10_design/processes/00_FSM_PATTERN.md` | `processes/00_FSM_PATTERN.md` | mirror | done |
| `10_design/processes/99_PROCESS_COVERAGE.md` | `processes/99_PROCESS_COVERAGE.md` | mirror | done |
| `10_design/processes/FSM-01_student-enrollment.md` | `processes/FSM-01_student-enrollment.md` | mirror | done |
| `10_design/processes/FSM-02_school-transfer.md` | `processes/FSM-02_school-transfer.md` | mirror | done |
| `10_design/processes/FSM-03_tutor-course-lifecycle.md` | `processes/FSM-03_tutor-course-lifecycle.md` | mirror | done |
| `10_design/processes/FSM-04_student-expulsion.md` | `processes/FSM-04_student-expulsion.md` | mirror | done |
| `10_design/processes/FSM-05_intra-school-transfer.md` | `processes/FSM-05_intra-school-transfer.md` | mirror | done |
| `10_design/processes/FSM-06_section-enrollment.md` | `processes/FSM-06_section-enrollment.md` | mirror | done |
| `10_design/processes/FSM-07_city-relocation.md` | `processes/FSM-07_city-relocation.md` | mirror | done |
| `10_design/processes/FSM-08_academic-leave.md` | `processes/FSM-08_academic-leave.md` | mirror | done |
| `10_design/processes/FSM-09_year-promotion.md` | `processes/FSM-09_year-promotion.md` | mirror | done |
| `10_design/processes/FSM-10_education-form-change.md` | `processes/FSM-10_education-form-change.md` | mirror | done |
| `10_design/processes/FSM-20_teacher-vetting.md` | `processes/FSM-20_teacher-vetting.md` | mirror | done |
| `10_design/processes/FSM-21_teacher-sanctions.md` | `processes/FSM-21_teacher-sanctions.md` | mirror | done |
| `30_roadmap/01_IMPL_ROADMAP.md` | `30_roadmap/01_IMPL_ROADMAP.md` | mirror | done |
| `30_roadmap/02_CHILD_PLANS.md` | `30_roadmap/02_CHILD_PLANS.md` | mirror | done |
| `30_roadmap/03_FOUNDER_DECISIONS.md` | `30_roadmap/03_FOUNDER_DECISIONS.md` | mirror | done |
| `30_roadmap/04_DOCS_SYNC_MANIFEST.md` | `30_roadmap/04_DOCS_SYNC_MANIFEST.md` | mirror | done |
| `consolidation-map.md` | `consolidation-map.md` | mirror | done |
| `delta-schema-v2.md` | `delta-schema-v2.md` | mirror | done |
| `00_INVENTORY.md` | — (исключение: superseded D1, F-62, только в архиве) | excluded | done |

Итог: 53 файла зеркалированы побайтно + ADR (54-я цель) переехал в `docs/03_Dev/ADR/`,
2 файла исключены явно (см. выше). `cmp` каждой пары источник/цель — 0 расхождений
(проверено до правки frontmatter `moved-from`, которая меняет только цель).
