---
title: Consolidation Map — merge EDUFY + EDUFY-CORE в EDUFY-2
plan: EDUFY-2
item: P0.1
created: 2026-07-11
moved-from: plans/EDUFY-2/root/consolidation-map.md
---

# Карта консолидации EDUFY + EDUFY-CORE → EDUFY-2

Инвентарь **всех** файлов обоих деревьев (`find plans/EDUFY plans/EDUFY-CORE -type f` = 60
файлов, покрыто 60/60) с вердиктом по каждому. Вход P0.2 (физический merge). Карта
следует Implementation Rules `phases/P0.md` §P0.1: живой канон EDUFY (`10_design/`,
`20_research/`, `00_VISION.md`) → `EDUFY-2/root/` (долгоживущее) / `EDUFY-2/20_research/`
(research); оболочки планов (`plan.md`/`phases/`/`handoff.md`/`RUNBOOK.md`) обоих →
`plans/archive [removed from tree 2026-10-10]/<ID>/`; `EDUFY-CORE/00_INVENTORY.md` → `EDUFY-2/root/`.

Два файла вне явного перечня правила (`30_roadmap/**`, `artifacts/edufy-additional.md`)
классифицированы по аналогии — раздел «Пограничные решения» ниже.

## Легенда типов

- **design-канон** — живая проектная документация схемы v2 (переносится, содержание не трогается).
- **research** — research-артефакты (Perplexity/аналитика), переносятся в `20_research/`.
- **done-факт** — зафиксированный результат исполнения EDUFY-CORE P0.1 (ветка/guard/baseline), не переделывается.
- **оболочка** — механика плана (`plan.md`, `phases/*.md`, `handoff.md`, `RUNBOOK.md`), архивируется как есть.

## 1. EDUFY — `plans/EDUFY/` (51 файл)

### 1.1 Корень + design-канон (16 файлов)

| Источник | Тип | Назначение | Правка ссылок |
|:--|:--|:--|:--|
| `plans/EDUFY/00_VISION.md` | design-канон | `EDUFY-2/root/00_VISION.md` | нет |
| `plans/EDUFY/10_design/01_CONCEPT.md` | design-канон | `EDUFY-2/root/10_design/01_CONCEPT.md` | нет |
| `plans/EDUFY/10_design/02_DATA_MODEL.md` | design-канон | `EDUFY-2/root/10_design/02_DATA_MODEL.md` | нет |
| `plans/EDUFY/10_design/03_GLOSSARY.md` | design-канон | `EDUFY-2/root/10_design/03_GLOSSARY.md` | да — содержит упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить при P0.2/P0.3 (историческое vs живое) |
| `plans/EDUFY/10_design/04_ACCESS_MODEL.md` | design-канон | `EDUFY-2/root/10_design/04_ACCESS_MODEL.md` | нет |
| `plans/EDUFY/10_design/05_CAPABILITY_MAP.md` | design-канон | `EDUFY-2/root/10_design/05_CAPABILITY_MAP.md` | нет |
| `plans/EDUFY/10_design/06_SCHEMA_CROSSCHECK.md` | design-канон | `EDUFY-2/root/10_design/06_SCHEMA_CROSSCHECK.md` | нет |
| `plans/EDUFY/10_design/07_AI_AGENTS_REGISTRY.md` | design-канон | `EDUFY-2/root/10_design/07_AI_AGENTS_REGISTRY.md` | нет |
| `plans/EDUFY/10_design/08_AI_AGENT_LAYER.md` | design-канон | `EDUFY-2/root/10_design/08_AI_AGENT_LAYER.md` | нет |
| `plans/EDUFY/10_design/09_VOICE_LOOP.md` | design-канон | `EDUFY-2/root/10_design/09_VOICE_LOOP.md` | нет |
| `plans/EDUFY/10_design/10_AI_DATA_CONTRACT.md` | design-канон | `EDUFY-2/root/10_design/10_AI_DATA_CONTRACT.md` | нет |
| `plans/EDUFY/10_design/11_EVAL_SAFETY.md` | design-канон | `EDUFY-2/root/10_design/11_EVAL_SAFETY.md` | нет |
| `plans/EDUFY/10_design/12_MONETIZATION.md` | design-канон | `EDUFY-2/root/10_design/12_MONETIZATION.md` | нет |
| `plans/EDUFY/10_design/13_KNOWLEDGE_BASE.md` | design-канон | `EDUFY-2/root/10_design/13_KNOWLEDGE_BASE.md` | да — упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить |
| `plans/EDUFY/10_design/14_CONTENT_PIPELINE.md` | design-канон | `EDUFY-2/root/10_design/14_CONTENT_PIPELINE.md` | да — упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить |
| `plans/EDUFY/10_design/15_REALTIME_TUTOR.md` | design-канон | `EDUFY-2/root/10_design/15_REALTIME_TUTOR.md` | да — упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить |

### 1.2 `10_design/domains/` — доменные проходы DP-01..08 (8 файлов)

| Источник | Тип | Назначение | Правка ссылок |
|:--|:--|:--|:--|
| `plans/EDUFY/10_design/domains/DP-01_identity-settings.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-01_identity-settings.md` | нет |
| `plans/EDUFY/10_design/domains/DP-02_org-schedule.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-02_org-schedule.md` | нет |
| `plans/EDUFY/10_design/domains/DP-03_journal.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-03_journal.md` | нет |
| `plans/EDUFY/10_design/domains/DP-04_messenger-moderation.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-04_messenger-moderation.md` | нет |
| `plans/EDUFY/10_design/domains/DP-05_social-showcase.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-05_social-showcase.md` | нет |
| `plans/EDUFY/10_design/domains/DP-06_ai-agents.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-06_ai-agents.md` | нет |
| `plans/EDUFY/10_design/domains/DP-07_billing-credits.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-07_billing-credits.md` | нет |
| `plans/EDUFY/10_design/domains/DP-08_cross-cutting.md` | design-канон | `EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md` | нет |

### 1.3 `20_research/` (10 файлов)

| Источник | Тип | Назначение | Правка ссылок |
|:--|:--|:--|:--|
| `plans/EDUFY/20_research/A-02_docs-audit.md` | research | `EDUFY-2/20_research/A-02_docs-audit.md` | да — упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить |
| `plans/EDUFY/20_research/A-03_loqum-contract.md` | research | `EDUFY-2/20_research/A-03_loqum-contract.md` | нет |
| `plans/EDUFY/20_research/EDUFY-Deep-Research-v2-Full.md` | research | `EDUFY-2/20_research/EDUFY-Deep-Research-v2-Full.md` | нет |
| `plans/EDUFY/20_research/R-00_foundation-research-log.md` | research | `EDUFY-2/20_research/R-00_foundation-research-log.md` | нет |
| `plans/EDUFY/20_research/R-03_ai-agents-edu.md` | research | `EDUFY-2/20_research/R-03_ai-agents-edu.md` | нет |
| `plans/EDUFY/20_research/R-04_school-social.md` | research | `EDUFY-2/20_research/R-04_school-social.md` | нет |
| `plans/EDUFY/20_research/R-05_monetization.md` | research | `EDUFY-2/20_research/R-05_monetization.md` | нет |
| `plans/EDUFY/20_research/R-06_realtime-video.md` | research | `EDUFY-2/20_research/R-06_realtime-video.md` | нет |
| `plans/EDUFY/20_research/R-07_video-pipeline-costs.md` | research | `EDUFY-2/20_research/R-07_video-pipeline-costs.md` | нет |
| `plans/EDUFY/20_research/R-08_content-legal.md` | research | `EDUFY-2/20_research/R-08_content-legal.md` | нет |

### 1.4 `30_roadmap/` (4 файла) — пограничное, см. §4

| Источник | Тип | Назначение | Правка ссылок |
|:--|:--|:--|:--|
| `plans/EDUFY/30_roadmap/01_IMPL_ROADMAP.md` | design-канон (roadmap) | `EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` | нет |
| `plans/EDUFY/30_roadmap/02_CHILD_PLANS.md` | design-канон (roadmap) | `EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md` | да — упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить |
| `plans/EDUFY/30_roadmap/03_FOUNDER_DECISIONS.md` | design-канон (roadmap) | `EDUFY-2/root/30_roadmap/03_FOUNDER_DECISIONS.md` | нет |
| `plans/EDUFY/30_roadmap/04_DOCS_SYNC_MANIFEST.md` | design-канон (roadmap) | `EDUFY-2/root/30_roadmap/04_DOCS_SYNC_MANIFEST.md` | да — упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить |

### 1.5 `artifacts/` (1 файл) — пограничное, см. §4

| Источник | Тип | Назначение | Правка ссылок |
|:--|:--|:--|:--|
| `plans/EDUFY/artifacts/edufy-additional.md` | сырой вход владельца (историческое сырьё, предшествует design-канону) | `EDUFY-2/artifacts/edufy-additional.md` | нет |

### 1.6 Оболочка плана (12 файлов)

| Источник | Тип | Назначение | Правка ссылок |
|:--|:--|:--|:--|
| `plans/EDUFY/plan.md` | оболочка | `plans/archive/EDUFY/plan.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/handoff.md` | оболочка | `plans/archive/EDUFY/handoff.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/RUNBOOK.md` | оболочка | `plans/archive/EDUFY/RUNBOOK.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P0.md` | оболочка | `plans/archive/EDUFY/phases/P0.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P1.md` | оболочка | `plans/archive/EDUFY/phases/P1.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P2.md` | оболочка | `plans/archive/EDUFY/phases/P2.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P3.md` | оболочка | `plans/archive/EDUFY/phases/P3.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P4.md` | оболочка | `plans/archive/EDUFY/phases/P4.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P5.md` | оболочка | `plans/archive/EDUFY/phases/P5.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P6.md` | оболочка | `plans/archive/EDUFY/phases/P6.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P7.md` | оболочка | `plans/archive/EDUFY/phases/P7.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY/phases/P8.md` | оболочка | `plans/archive/EDUFY/phases/P8.md [removed from tree 2026-10-10]` | нет (историческое) |

Итого EDUFY: 16 + 8 + 10 + 4 + 1 + 12 = **51 файл**.

## 2. EDUFY-CORE — `plans/EDUFY-CORE/` (9 файлов)

| Источник | Тип | Назначение | Правка ссылок |
|:--|:--|:--|:--|
| `plans/EDUFY-CORE/00_INVENTORY.md` | done-факт (as-is-инвентарь + freeze-baseline) | `EDUFY-2/root/00_INVENTORY.md` | да — упоминание `plans/EDUFY-CORE`/`plans/EDUFY/`, сверить |
| `plans/EDUFY-CORE/plan.md` | оболочка | `plans/archive/EDUFY-CORE/plan.md [removed from tree 2026-10-10]` | да — здесь же дописывается подтверждение `Paused By: EDUFY-2` (уже есть, см. §3 handoff.md) — сверка в P0.3, не правка в P0.2 |
| `plans/EDUFY-CORE/handoff.md` | оболочка (несёт carried-forward done-facts текстом, см. §3) | `plans/archive/EDUFY-CORE/handoff.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY-CORE/phases/P0.md` | оболочка | `plans/archive/EDUFY-CORE/phases/P0.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY-CORE/phases/P1.md` | оболочка | `plans/archive/EDUFY-CORE/phases/P1.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY-CORE/phases/P2.md` | оболочка | `plans/archive/EDUFY-CORE/phases/P2.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY-CORE/phases/P3.md` | оболочка | `plans/archive/EDUFY-CORE/phases/P3.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY-CORE/phases/P4.md` | оболочка | `plans/archive/EDUFY-CORE/phases/P4.md [removed from tree 2026-10-10]` | нет (историческое) |
| `plans/EDUFY-CORE/phases/P5.md` | оболочка | `plans/archive/EDUFY-CORE/phases/P5.md [removed from tree 2026-10-10]` | нет (историческое) |

Итого EDUFY-CORE: **9 файлов**.

**Проверка покрытия:** `find plans/EDUFY plans/EDUFY-CORE -type f | wc -l` = 60;
51 (EDUFY) + 9 (EDUFY-CORE) = 60. ✅ Все файлы учтены, 0 пропусков.

## 3. Carried-forward done-facts EDUFY-CORE (для P7 roadmap-перекладки)

Дословно из `plans/EDUFY-CORE/handoff.md` (HANDOFF — 2026-07-08 — after P0.1):

> Ветка `feat/edufy-core` создана в `~/projects/edufy` (от `chore/bootstrap-base`, 1 коммит
> впереди `origin/main`). Additive-only guard-скрипт `scripts/check-additive-migrations.sh`
> (POSIX sh) отвергает `dropColumn`/`renameColumn`/`->change()`/`dropForeign`/`ALTER...TYPE`
> внутри `Schema::table(...)` на новых миграциях, пропускает `Schema::create(...)` и
> nullable-добавления, поддерживает маркер-исключение `// additive-exempt:`; протестирован на
> 4 фикстурах (bad/good/create/exempt). Guard подключён в CI
> (`.github/workflows/tests.yml`, шаг `Additive-only migrations guard`, `fetch-depth: 0` +
> `--baseline origin/main`). `plans/EDUFY-CORE/00_INVENTORY.md` создан — 11 as-is-таблиц с
> фактическими колонками (users, org_schools, org_classes, idt_school_staff,
> idt_class_subjects, idt_student_enrollments, idt_parent_links, idt_consents,
> lsn_assignments, parent_dashboards, audit_log), freeze-baseline репо
> `f81f4281b3e8c069e2a629e1a36dfb6ecd3c798f` и дизайн-дока `c193064`, 3 расхождения
> дизайн↔код зафиксированы (`notifications`-таблицы физически нет — создаётся в W4;
> `org_rooms`/`org_buildings`, `jrn_grade_scales` — новые таблицы волн, не as-is). Коммит
> `61c6df4` в `~/projects/edufy` — только 2 файла плана; посторонние незакоммиченные
> docs-sync правки рабочего дерева (35 файлов) не тронуты.

**Remaining (не переделывать, наследуется как открытый пункт для будущего плана-потомка
после P7):** P0.2–P0.4 EDUFY-CORE (движок `set_`+резолвер, сид-реестр ключей,
тест/фабрика-обвязка), затем детализация+исполнение P1(W1)→P2(W2)→P3(W3)→P4(W4)→P5
(интеграция/приёмка Ф1) — реализационный roadmap, перекладывается в EDUFY-2 P7 (D3 плана).

**Open risks (наследуются без изменений):** риски из `03_FOUNDER_DECISIONS.md`
(EDUFY-2 `root/30_roadmap/03_FOUNDER_DECISIONS.md` после P0.2), CORE-механику не блокируют
(D8 EDUFY-CORE). Рабочее дерево `~/projects/edufy` несёт ~35 незакоммиченных docs-sync
файлов постороннего происхождения — будущие exec-items не должны их трогать (коммитить
явными путями, не `git add -A`).

## 4. Пограничные решения (файлы вне явного перечня Implementation Rules)

Implementation Rules `phases/P0.md` §P0.1 явно перечисляют только `10_design/`,
`20_research/`, `00_VISION.md` как «живой канон → EDUFY-2» и `plan.md`/`phases/`/
`handoff.md`/`RUNBOOK.md` как «оболочки → archive». Два узла дерева EDUFY не входят
буквально ни в один список:

- **`30_roadmap/*` (4 файла).** Содержание — не механика плана (не `plan.md`/`phases/`),
  а предметные роадмап-решения (`01_IMPL_ROADMAP.md`, `02_CHILD_PLANS.md`,
  `03_FOUNDER_DECISIONS.md`, `04_DOCS_SYNC_MANIFEST.md`), явно нужные P7 («перекладка
  реализационного roadmap» — plan.md §1). Классифицированы как **design-канон (roadmap)**
  по аналогии с `10_design/`, перенесены в `EDUFY-2/root/30_roadmap/` (не archive — иначе
  P7 не сможет их читать как живой вход). Решение не блокирует P0.1 (не искажает
  D2/D3), но фиксируется явно, а не молча.
- **`artifacts/edufy-additional.md` (1 файл).** Сырой текстовый вход основателя
  (транскрипт идеи), исторически предшествующий design-канону — не design-документ, не
  research, не оболочка плана. По аналогии с `EDUFY-2/artifacts/inbox-2026-07-11-user-theses.md`
  (тот же жанр: сырые тезисы владельца) — отнесён к `EDUFY-2/artifacts/`.

Оба решения — интерпретация буквы Implementation Rules с сохранением духа (§P0.1 Why:
«merge без карты = потеря провенанса»); ни один файл не потерян и не отправлен в archive
«на глаз». Если владелец/close-агент сочтёт классификацию неверной — правка тривиальна
(`git mv` внутри EDUFY-2, без повторного P0.1).
