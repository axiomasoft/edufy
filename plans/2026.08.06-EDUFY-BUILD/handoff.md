# HANDOFF — 2026-08-07 — after P0.4

**Next:** ЗАПУСК ВРУЧНУЮ: frontier/high — `task:plan-run 2026.08.06-EDUFY-BUILD P0.5`
(solo)

| Параметр | Значение |
|:--|:--|
| Model | opus |
| Thinking | high — балансовый гейт AI-кредитов и сериализация ledger, high-stakes по SKILL §7 |
| Capabilities | — |
| Context | continue (/clear) — ручной item |
| Суть | Целостность денег: балансовый гейт (инв. 48), сериализация проводок `bil_credit_entries`/`mkt_author_ledger`, ночная реконсиляция с чекпоинтом, идемпотентность платежей/покупок, валюта авторского леджера, инварианты возврата/выплаты |

````
/model opus
/effort high
/task:plan-run 2026.08.06-EDUFY-BUILD P0.5
````

**Done:**

- **P0.4 закрыт (🟠 Done with deviations, 2026-08-07).** Все 12 находок триажа
  (F-1/F-2/F-4/F-7/F-8/F-9/F-11/F-12/F-13/F-14/F-17/F-18) внесены в канон;
  статус дописан построчно в `research/01-audit-triage.md` §3 P0.4.
- **§0.3 «Контракт партиционирования и retention»** — новый подраздел БД-спеки:
  `DETACH`+`DROP TABLE` (не `DELETE`), PK партиционированной таблицы —
  составной `(id, <партиционная колонка>)` (требование PostgreSQL), минимальная
  версия PostgreSQL зафиксирована явной строкой — **16** (пин D190).
- **Пять таблиц партиционированы**: `lsn_events` (понедельно, ключ `ts`,
  retention `set_`-ключ `ai.lsn_events_retention_days`=90), `audit_log`
  (помесячно, +колонка `school_id`, `set_`-ключ `audit.retention_days`=1095 с
  `platform_minimum` = легальный пол ФЗ-152), `notifications` (помесячно,
  `set_`-ключ `ntf.retention_days`=365), `msg_bridge_events` (понедельно,
  константа 30 дней), и **новая `ai_task_payloads`** (понедельно, `set_`-ключ
  `ai.ai_task_payloads_retention_days`=90).
- **F-9 исполнена с material-отклонением (Known Deviations P0.4 п. 1):**
  директива требовала партиционировать `ai_tasks` — вместо этого
  партиционируется новая `ai_task_payloads` (input/output вынесены туда),
  `ai_tasks` остаётся непартиционированным. Причина — PostgreSQL требует,
  чтобы PK партиционированной таблицы включал партиционную колонку; композитный
  PK на `ai_tasks` сделал бы одноколоночные FK `ai_task_id → ai_tasks`
  невозможными в восьми местах канона, пять из которых (`mod_reports`,
  `soc_post_meta`, `mkt_submissions`, §3.5/§3.6/§3.19) вне `Files` P0.4.
  Статус item'а — `🟠`, не `🟢`, именно из-за этого отклонения (status-rule:
  «Scope Included исполнен иначе, чем предписано» — material, независимо от
  качества замены).
- **Индексы:** `jrn_marks` (+2), `jrn_attendance`+`jrn_class_sessions`
  (денормализация `date` +2 индекса, `unique` → `UNIQUE NULLS NOT DISTINCT`),
  `jrn_submissions` (+2), `att_files` (+2 индекса + материализованный
  `purge_guard_active`), `notifications` (partial index дайджеста + джиттер).
- **§3.13 «Контракт инкрементальности ночных витрин»** (F-12): окно `D-1`,
  отдельный backfill-режим, SLA 06:00, неизменность прошлых строк — применён к
  `jrn_school_analytics_daily` и `gov_ministry_school_stats_daily` (§3.14, вне
  бракета `Files` — Known Deviation п. 3, тот же прецедент, что P0.3 п. 2).
- **§3.12 «Контракт кэша резолвера»** (F-18): ключ, TTL 60с, синхронная
  инвалидация `afterCommit`.
- **DP-08 §4.2** обновлён: 6 новых `set_`-ключей P0.4 зарегистрированы,
  счётчик секции — 5(DP-08)+6(P0.4)=11.
- Гейт `bash scripts/check-carry-forward.sh` — **GREEN** (156 файлов, 0 MISSING).
- `plan-lint.py --baseline HEAD` — 0 ERROR / 2 WARN (оба — существовавшие до
  P0.3 ложные срабатывания), новых от диффа item'а: 0.
- Коммит item'а: `9919896`; bookkeeping — см. `## 6. Update Log`.

**Remaining:**

- **108 items в 16 фазах ещё открыты** (112 всего; P0.1 🟠, P0.2 🟢, P0.3 🟢,
  P0.4 🟠). Порядок строго фазовый (P0 → … → P15), кроме трёх легализованных
  исключений (P0.14→P0.9, P0.16→P0.15, P14.5→P14.2/P14.4).
- **Следующий шаг — P0.5** (`frontier/high`, `Exec = manual`, solo):
  балансовый гейт AI-кредитов, сериализация ledger, ночная реконсиляция с
  чекпоинтом, идемпотентность платежей/покупок. High-stakes (финансовая
  целостность, SKILL §7) — открытые design-решения на стыке денег и AI-контура.
- **Обслуживание `att_files.purge_guard_active`** (P0.4 Pending Work п. 2) —
  решение волновой фазы `P5.1`.
- **`19_MODULE_MAP.md` не приписывает `notifications` модулю Notifications**
  (P0.4 Pending Work п. 1) — реестр адресатов класса A `P0.15`.
- **Гейт владельца при закрытии P13:** активировать P14 или пойти по fallback **D195**.
- **Обязательство владельца, не адресованное ни одному item'у:** bootstrap плана-преемника
  презентационного слоя (D189) — напоминание держит `P15.3`.

**Sources of truth:**

- `plan.md` — Meta (v0.18.0, PostgreSQL 16, Last Updated 2026-08-07), §2 Execution Rules,
  §3 Routing (112 строк), §4 Status Board (P0 🟡, 2/16 🟢), §5 D1–D200, §7 Contracts.
- `phases/P0.md` — контракт-блок + DoR + items; P0.1–P0.4 Completion Notes несут
  полный провенанс; три отчёта `## Audit design — 2026-08-07`.
- `research/01-audit-triage.md` — §3 P0.2/P0.3/P0.4 несут колонку статуса построчно;
  §4 «Вердикты „не чиним“» — F-30 → D197.
- **Канон — `docs/03_Dev/design/**` + `docs/03_Dev/Database_Schema (Edufy).md`** (D183).
  Архив EDUFY-2/EDUFY-SCHOOL — `plans/archive/**` (read-only провенанс).
- `roadmap.md` — карта запусков (батч B1 = P0.2 + P0.3, закрыт; P0.4 закрыт solo; P0.5 — solo).

**Open risks:**

- **F-9-заместитель `ai_task_payloads`** не назван нигде в каноне ДО P0.4 — новая
  таблица, потребители (если появятся — например, детальный просмотр задачи
  агента в будущем UI) должны знать о разделении `ai_tasks`/`ai_task_payloads`;
  адресат при пересборке roadmap/карты модулей — `P0.15`.
- **Восемь висячих ссылок на снятые `seq`** в канон-документах ВНЕ `Files` P0.3
  (не тронуты P0.4) — адресат реестра класса A `P0.15`.
- **`DP-07` §2.5 ссылается на `ai_tasks.credit_entry_id`**, которой в целевой схеме нет
  (снята P0.2/F-72). Правка — финансовая механика, адресат `P0.5`.
- **Условие корректности цепочки ledger введено, но механизм — нет:** вердикт
  `P0.5` (F-6).
- **Снятое нормативно ≠ удалённое физически:** `scripts/check-additive-migrations.sh` и его
  шаг в `.github/workflows/tests.yml` живы. Удаление — фаза **P1**.
- **`04_ACCESS_MODEL.md` §1 расходится с каноном** (`users.role`, F-71) — реестр класса A
  **`P0.15`**.
- **Остаточный lost-update по `feature_usages.used`** (D197) — структурного фикса на
  стороне Edufy нет.
- **Карта волн §6 БД-спеки унаследована от as-is-эпохи** — до пересборки `P0.15` (F-66).
- Шесть docs-проекций расходятся с каноном; D183/D194 запрещают их правку.
- **36 открытых вопросов** (`open-questions.md`) — гейты владельца в P0.13/P0.14; ни один
  не блокирует P0.5.
- **Два WARN линтера плана — ложные срабатывания, существовавшие до P0.3** (`0 ERROR /
  2 WARN`) — адресат `P0.15` либо реопен резолвера `plan_lint.py`.
- **Посторонний дифф в дереве:** `.gitignore` (модифицирован до старта item'ов
  этой серии, вне `Files` — не тронут, не закоммичен) + неотслеживаемые
  `.swissknife/`, `.claude/.maind-feature-log.last`,
  `plans/2026.08.06-EDUFY-BUILD/.claude|.swissknife/`.

**Workarounds/Deferred/Open questions:**

- **Workarounds:** нет.
- **Deferred:** синхронизация восьми ссылок на `seq` в потребителях канона (`P0.15`);
  `DP-07` §2.5 vs снятая `ai_tasks.credit_entry_id` (`P0.5`); механизм сериализации
  проводок счёта (`P0.5`, F-6); `ON DELETE` нового FK `subscription_id` (`P0.6`);
  регистрация окна перекрытия K-6 и лимита K-7 как `set_`-ключей, если понадобится
  школьный override (`P0.15`); физическое удаление additive-guard и его CI-шага (`P1`);
  приведение шести docs-проекций в соответствие источнику (docs-слой после архивации
  плана); синхронизация `19_MODULE_MAP.md` для `notifications` (`P0.15`); обслуживание
  `att_files.purge_guard_active` (`P5.1`); ссылка на `ai_task_payloads` в карте
  модулей/roadmap (`P0.15`).
- **Open questions:** OQ-1…OQ-36 в `open-questions.md`; ни один не блокирует P0.5.
