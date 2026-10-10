---
tags: [edufy, roadmap, plan-artifact]
created: 2026-07-08
updated: 2026-08-07
revised-by: EDUFY-2 P7.2 · 2026.08.06-EDUFY-BUILD P0.2 (§6/§7 п.2 — greenfield)
status: draft
moved-from: plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md
---

# 02_CHILD_PLANS — Реестр планов-потомков (P8.2, ревизия EDUFY-2 P7.2)

> Выход P8.2 (Fable/high, 2026-07-08), ревизован волной EDUFY-2 (P7.2, Fable/high,
> 2026-07-11). Источник: `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md`
> (фазы Ф1–Ф4 + ревизия §0-Р), `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md`
> §6/§10 (волны) + `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` (26 дельт волны,
> инв. 74–102). Roadmap-фазы НЕ переопределены — только перенарезаны на
> исполняемые единицы. Физические файлы `plans/<child-ID>/` НЕ созданы — это
> работа будущих `/task:plan-design new`.

## 0-Р. Ревизия EDUFY-2 (P7.2)

Гейт ревизии — P7.1 cross-audit `VERDICT: ATTENTION` (0 blocker;
`05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P7-cross-audit.md`). Что изменилось:

1. **PLAN-ID первого потомка заменён.** ~~`EDUFY-CORE`~~ — superseded (D2
   EDUFY-2): этот PLAN-ID занят слитым и архивированным планом
   (`plans/archive/EDUFY-CORE/ [removed from tree 2026-10-10]`), его done-факты carried-forward — §6.
   Наследник учебного ядра получает **кодовое имя `EDUFY-SCHOOL`**; фактический
   ID — date-based по plan-protocol 2.0, чеканится при создании потомка (здесь —
   только codename; то же верно для всех остальных codename реестра).
2. **Все входные артефакты перебазированы** на живые пути `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/…`
   (старая база `plans/EDUFY/…` архивирована) + дополнены deliverables волны
   (delta-schema, FSM-спеки P3, спеки потребления P4, карта модулей/ADR P5,
   полная БД-спека P6).
3. **Пять новых срезов волны включены** (трассировка — §0-Р.1); реестр
   пополнен двумя потомками: `EDUFY-GOV` (министерский контур) и
   `EDUFY-MARKET` (маркетплейс «на вырост»).
4. **Scope `EDUFY-COMMS` пересобран** под D4/D14: потребление SocKit/Chatom
   вместо собственных `soc_`/`msg_`-стеков (спеки 16/17/18, контракты
   v1.1/v1.2).
5. **Перекладка отложенных решений OQ-2/OQ-3/OQ-4** — §5 (молчаливая потеря OQ
   недопустима).
6. **Обязательства-предусловия потомков** (D10–D13, D15, D17, F-1) — §7.
7. Каждый потомок получил строку «Кодовые модули (P5)» — модульные границы по
   `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` (21 модуль, DAG) и ADR
   `ADR-mega-portal-architecture.md` (D15).

### 0-Р.1 Трассировка новых срезов волны: срез → фаза → волна/компонент → потомок → входные артефакты

| Срез волны EDUFY-2 | Фаза | Волна/компонент | Потомок | Входные артефакты EDUFY-2 |
|:--|:--|:--|:--|:--|
| **multi-school identity** + процессы переходов (§A/§B) | Ф1 | WD-1 (расширяет W1/W3) | `EDUFY-SCHOOL` | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` §1 №11–13, №20–22 + §2 (инв. 74–79, 91–96); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/processes/FSM-01,02,04,05,07,08,09,10` + `99_PROCESS_COVERAGE.md` §4 (delta-candidates); БД-спека P6 `~/projects/edufy/docs/03_Dev/Database_Schema (Edufy).md` §3.16/§3.17/§5; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-09_multi-school-identity.md`, `DP-12` |
| **секции** first-class (§A т.4) | Ф2 | WD-2 (`org_club*` поверх W1–W3-паттернов) | `EDUFY-SCHOOL` (поздний срез) | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` §1 №5–10, №23 (инв. 85–90); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/processes/FSM-06`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-11` (секции); модуль `Clubs` — `19_MODULE_MAP.md` |
| **министерский контур** (§C) | Ф2, активация — триггер B2G-пилота | WD-3 (`gov_` + членство чиновника; читает W9-агрегаты + WD-1-контингент) | `EDUFY-GOV` | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` §1 №1–4 (инв. 80–84); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-10` (мин-контур); `05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P1-gov-reporting-integrations.md`; D17 (k≥5); модуль `Government` |
| **соцсеть/мессенджер** на SocKit/Chatom (§D) | Ф2 | WD-4 = ревизия содержания W5/W6 (D4/D14) | `EDUFY-COMMS` | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/16_SOCKIT_CONSUMPTION.md` (v1.1) · `17_CHATOM_MESSENGER.md` (v1.1, D14) · `18_UGC_MODERATION.md` (v1.2) · `05-Projects/01-Products/Edufy/plans/EDUFY-2/artifacts/P4-contract-gap-register.md` · контракты `05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/contract-*` (privacy-scopes/events v1.1, prescreen v1.2 — SOCKIT D16–D22) |
| **маркетплейс «на вырост»** (§K) | Ф3, активация — явный триггер владельца (D9) | WD-5 (`mkt_`) | `EDUFY-MARKET` | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` §1 №14–19, №24–26 (инв. 97–102); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-13`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/processes/FSM-03`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P1-tutor-marketplace.md`; модуль `Marketplace` |

## 0. Принцип нарезки

Волны Ф1–Ф2 сгруппированы в потомков по **связности домена**, не 1:1 к волне
(анти-паттерн «9 сессий за один файл», D18/D20): один потомок = один автор =
один связный кусок предметной области с собственным набором дизайн-доков.
Ф3 (контент-движок) разбита на «знание» и «продакшн/real-time», т.к. это два
разных технологических контура с разными юр-гейтами (G3 vs G4/G5/G6) и разным
темпом старта (KB может начаться параллельно Ф1). Ф4 (Backlog) потомка не
получает — активируется по триггеру §15 карты, не запланирована заранее.

*Дополнение ревизии P7.2:* тот же принцип связности дал два новых потомка —
`EDUFY-GOV` (изолированный `gov_`-контур, инв. 80–84: смешивать с ядром нельзя,
изоляция — самая дорогая точка утечки по pre-mortem P2/D10) и `EDUFY-MARKET`
(платформенный контур `mkt_` без `school_id`, инв. 97 — отдельный автор,
отдельные юр-развилки D9). Оба активируются по триггеру, не по календарю.
Секции (WD-2) НЕ выделены в потомка — домен `org_`/паттерны журнала, тот же
автор, что учебное ядро (Rule: связность домена).

## 1. Реестр планов-потомков

### EDUFY-SCHOOL — Учебное ядро: орг-структура, identity/членства/переходы, расписание, журнал, секции, файлы/уведомления

Наследник ~~`EDUFY-CORE`~~ (superseded, D2 — см. §0-Р п.1 и carried-forward §6).

| Поле | Значение |
|:--|:--|
| PLAN-ID | **`2026.07.12-EDUFY-SCHOOL`** ✅ bootstrapped (potomok №1, 2026-07-12, Fable/high; дом — репо `~/projects/edufy/plans/2026.07.12-EDUFY-SCHOOL`) |
| Title | Edufy v2 — учебное ядро школы: здания/классы/периоды, multi-school identity и движение контингента, расписание, журнал/ДЗ-поток, секции, файлы и уведомления |
| Scope (волны) | W1 (`set_`+`org_`) **+ WD-1** (identity-дельта: `idt_school_enrollments`/`idt_student_transfers`/`idt_enrollment_leaves`, №20–22, координаторы FSM-04/05, `idt_staff_verifications`), W2 (`sch_`+`org_class_groups`), W3 (`jrn_`+`jrn_mark_disputes` + `+left_reason`), W4 (`att_`+`ntf_`; судьба msg-ветки `att_files` — 17 §7), **WD-2** (секции `org_club*`, Ф2 — поздний срез) |
| Scope (capability) | M0 (резолвер `set_`, онбординг, **двухзерновая модель членства** — инв. 91–96, согласия), M1, M2, M3, M12 — состав как в P8.2; **+ процессы переходов** FSM-01/02/04/05/07/08/09/10 (зачисление, межшкольный перевод, отчисление, внутришкольный перевод, смена города, академотпуск, годовой переход, смена формы), **+ верификация учителя** FSM-20 (санкции/апелляции FSM-21 — у `EDUFY-COMMS`/Moderation), **+ секции first-class** FSM-06 (инв. 85–90) |
| Кодовые модули (P5) | `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Timetable`, `Journal`, `Clubs` (WD-2), `Files`, `Notifications` — `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` §3.1–3.3, §3.8, §3.9, §3.12, §6 (W1–W4); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` (§1 №5–13/20–23, §2 канон инв. 74–102, §3 консолидации, §5 enum-реестр); БД-спека P6 `~/projects/edufy/docs/03_Dev/Database_Schema (Edufy).md` (полная схема + §5 enforcement-реестр + backfill-спека D11); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/processes/00_FSM_PATTERN.md` + FSM-01..10, FSM-20 + `99_PROCESS_COVERAGE.md` §4; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-01`, `DP-02`, `DP-03`, `DP-08` (retention/каскадная матрица/erasure), `DP-09`, `DP-11`, `DP-12`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/03_GLOSSARY.md`; `04_ACCESS_MODEL.md`; `05_CAPABILITY_MAP.md` (M0/M1/M2/M3/M12); `19_MODULE_MAP.md` + `adr/ADR-mega-portal-architecture.md` (D15); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §0-Р, §2 Ф1, §5.Ф1 |
| Carried-forward | §6 (дословно): ветка `feat/edufy-core`, additive-guard + CI-шаг, `root/00_INVENTORY.md` baseline `f81f4281` — **не переделывать**, вход потомка; remaining P0.2–P0.4 EDUFY-CORE — первые слои этого плана |
| Отложенные решения | OQ-2 (owner), OQ-3 (юр-пакет J5) — §5 |
| Зависимости | — (первый в графе). Соц-фасад секций (`org_clubs.community_id → soc_communities`) — nullable FK, дефолт `clubs.soc_facade_auto_create=false`: WD-2 не ждёт `EDUFY-COMMS`, фасад активируется после него |
| Порядок | 1 (запускается немедленно; гейт D13 — §7 п.4) |
| Routing-заметка | `plan-design` — Fable/high (D2, декомпозиция 4 волн + 2 срезов, инварианты D13/54/55 + 74–96). `plan-exec`: **P0-слой — модульный скелет `Modules/<Name>` + Deptrac/Pest-enforcement (D15) + инвариант-тесты первым слоем W1 (D10)**; механические миграции/CRUD — Sonnet/medium; узлы с инвариантами (двухзерновое членство + partial unique D12, каскадная матрица erasure, материализация сетки, формула весов, координаторы переходов, backfill D11) — Opus/high или Fable/high по решению `plan-design` |

### EDUFY-AI — AI-ядро: реестр агентов, ДЗ-проверка, лексика инвариантов

| Поле | Значение |
|:--|:--|
| PLAN-ID | кодовое имя `EDUFY-AI` (date-based ID — при создании) |
| Title | Edufy v2 — AI-агентный слой: реестр агентов, `ai_tasks` lifecycle, `homework_check` |
| Scope (волны) | W7 (`ai_`+`tch_`) |
| Scope (capability) | M8: реестр агентов + `ai_tasks` two-phase lifecycle, `homework_check` (замыкает ДЗ-поток M3); инвариант D13 (AI не пишет в `jrn_marks`); *ревизия P7.2:* + инв. 77/78 (карта знаний/AI-профиль — person-level, кросс-школьно виден только агрегат; платящий контекст `ai_tasks` — ровно один); морф-потребитель WD-5 (`mkt_submissions.ai_task_id`) — контракт готовится здесь, потребляет `EDUFY-MARKET` |
| Кодовые модули (P5) | `AiCore` (граница с `Tutoring` — `19_MODULE_MAP.md` §7) |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` §3.10, §6 (W7); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-06_ai-agents.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/07_AI_AGENTS_REGISTRY.md`; `08_AI_AGENT_LAYER.md`; `10_AI_DATA_CONTRACT.md`; `11_EVAL_SAFETY.md` (пороги/eval W7); `19_MODULE_MAP.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §2 Ф1, §5.Ф1 |
| Зависимости | `EDUFY-SCHOOL` (W3 `jrn_submissions`, W4 файлы — FK-цели `ai_tasks`) |
| Порядок | 2 |
| Routing-заметка | `plan-design` — Fable/high (D4: контракты AgenTools, инвариант D13 — точка решения без готовой опоры). `plan-exec`: контракт агента/two-phase lifecycle/инвариант D13-enforcement — Fable/high или Opus/high по риску; CRUD-обвязка реестра — Sonnet/medium |

### EDUFY-BILLING — AI-кредиты: ledger, резервация, реконсиляция

| Поле | Значение |
|:--|:--|
| PLAN-ID | кодовое имя `EDUFY-BILLING` (date-based ID — при создании) |
| Title | Edufy v2 — биллинг-расширение: AI-кредиты append-only ledger, реконсиляция трёх учётов |
| Scope (волны) | W8 (`bil_`) |
| Scope (capability) | M10: AI-кредиты ledger append-only, мягкая резервация (инв. 48), reset/rollover грантов, реконсиляция ledger×feature_usages×ai_tasks; as-is подписки/entitlements не переоткрываются. *Ревизия P7.2:* деньги маркетплейса — ВНЕ scope (`mkt_author_ledger` — владение `EDUFY-MARKET`, инв. 99); транзакционный слой покупок reuse `bil_invoices`/`bil_payments` без дельты — контракт reuse фиксируется здесь |
| Кодовые модули (P5) | `Billing` |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` §3.11, §6 (W8); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/12_MONETIZATION.md` §1–§5.7 (механика; §5.8 ценовые — решения основателя по `03_FOUNDER_DECISIONS.md`, НЕ вход этого плана); `19_MODULE_MAP.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §2 Ф1, §5.Ф1 |
| Зависимости | `EDUFY-AI` (W7 `ai_tasks` — отложенный FK на `bil_credit_entries`, циклическая ссылка решается as-is-паттерном) |
| Порядок | 3 |
| Routing-заметка | `plan-design` — Fable/high (финансовая механика, отложенный FK, инвариант неотрицательного баланса). `plan-exec`: ledger/резервация/реконсиляция-джоб — Opus/high (финансовая целостность); отчётные эндпоинты — Sonnet/medium |

### EDUFY-COMMS — Соцсеть/мессенджер на SocKit/Chatom, модерация, витрина, аналитика

**Scope пересобран ревизией P7.2 (D4/D14):** прежняя формулировка
~~«W5 (`msg_`+`mod_`), W6 (`soc_`+`pub_`) — собственные стеки»~~ superseded —
capability M4/M5 сохранены, носители заменены на пакеты экосистемы.

| Поле | Значение |
|:--|:--|
| PLAN-ID | кодовое имя `EDUFY-COMMS` (date-based ID — при создании) |
| Title | Edufy v2 — мессенджер на Chatom, соцсеть на SocKit, единый модерационный контур на ModKit, публичная витрина, read-model аналитика |
| Scope (волны) | W5 (ревизия D14: интеграция Chatom — панель `school_messenger`, `MessengerGate`, holding queue, bridge-inbox; host-таблицы `msg_policies`/`msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`/`msg_bridge_events`; легаси `msg_conversations`/`msg_conversation_participants`/`msg_messages` в реализацию НЕ идут — судьбы `17_CHATOM_MESSENGER.md` §7 + БД-спека §3.4), W6 (ревизия D4: потребление SocKit — tenant/actor/contour-резолюция, floor-матрица, `soc_post_meta`; легаси `soc_*` DP-05 умирает — 16 §5.1; `pub_` витрина остаётся собственной), W9 (read-models `jrn_parent_digest` c функц-unique инв. 79 + `jrn_school_analytics_daily`) |
| Scope (capability) | M4 (все 7 Must + род. чат Should — на Chatom), M5 (5 Must + достижения Should — на SocKit), M6 (витрина 2 Must + Should), M9 (дайджест + директорский дашборд); модерация: `PrescreenGate` поверх ModKit (спека 18), FSM-21 (санкции/апелляции учителя — `mod_sanctions`/`mod_appeals`; верификация FSM-20 — у `EDUFY-SCHOOL`), кризис-поток (сигнал → AiCore) |
| Кодовые модули (P5) | `Social`, `Messenger`, `Moderation`, `Showcase`, `Analytics` |
| Обязательство F-1 | P7.1 cross-audit (`05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P7-cross-audit.md`): safety-инварианты 25/26/29/30 в §5 БД-спеки цитируют D14-мёртвые носители — потомок обязан реализовать их на новых носителях (`chatom_messages`+`msg_moderation_records` / `msg_held_messages`+`mod_reports` / `chatom_members`) и покрыть инвариант-тестами первым слоем W5 (D10), если владелец не выберет точечный реопен P6 |
| Контракты (read-only) | `05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/contract-*` + `*.schema.json`: privacy-scopes v1.1.0, events v1.1.0, prescreen v1.2.0 (правки SOCKIT D16–D22, источник — EDUFY-2 P4.3). Дыра контракта → правка на стороне SOCKIT (новый D# донора), НЕ самоправка Edufy |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/16_SOCKIT_CONSUMPTION.md` (v1.1); `17_CHATOM_MESSENGER.md` (v1.1, D14); `18_UGC_MODERATION.md` (v1.2); `05-Projects/01-Products/Edufy/plans/EDUFY-2/artifacts/P4-contract-gap-register.md` (12 терминальных вердиктов); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` §3.4–3.7, §3.13, §6 (W5/W6/W9); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-04` (safety-чек-лист — носители новые, D14), `DP-05`, `DP-08` (retention msg/soc §5, digest D-4/D-5); `11_EVAL_SAFETY.md` (`mod.ai_prescreen_thresholds`, кризис-SLA); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/processes/FSM-21`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/20_research/R-08_content-legal.md` (152-ФЗ retention — юр-пакет); `19_MODULE_MAP.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §0-Р.2 (W5/W6), §2 Ф2, §5.Ф2 |
| Отложенные решения | OQ-4 (юр-пакет J6: age-gate 13+ DM ученик↔учитель + возрастной порог самосогласия) — §5 |
| Зависимости | `EDUFY-SCHOOL` (W4 файлы — вход W5; `Contingent` — резолюция контуров); `EDUFY-AI` (W7 — prescreen/кризис + W9 читает `ai_lesson_summaries`/`ai_recommendations` по FK); `EDUFY-BILLING` (W8 — W9 функционально читает `bil_credit_entries` burn, без FK); живые пакеты SocKit/Chatom/ModKit версий контрактов выше |
| Порядок | 4 |
| Routing-заметка | `plan-design` — Fable/high (safety-критичная механика: кризис-детекция, DM-запрет инв. 3, consent-гейт перетока, интеграционные швы трёх пакетов). `plan-exec`: safety-инварианты (25–30 на новых носителях, кризис-SLA, DM-запрет, consent-гейт) — Fable/high; адаптеры/панели/CRUD/дайджест-джоб — Sonnet/medium |

### EDUFY-KB — База знаний: наследование регион→школа→класс

| Поле | Значение |
|:--|:--|
| PLAN-ID | кодовое имя `EDUFY-KB` (date-based ID — при создании) |
| Title | Edufy v2 — база знаний `kb_`: методика-first, юр-workflow каталога учебников |
| Scope (волны) | W10 (`kb_`) — дельтой волны EDUFY-2 не затронута (§0-Р.2 roadmap) |
| Scope (capability) | Наследование регион→школа→класс; методика-экстракция своими словами (легальный путь, основной режим); наполнение текстами учебников — за юр-гейтом G3 |
| Кодовые модули (P5) | `ContentStudio` (kb-часть), `Library` (as-is опора) |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/13_KNOWLEDGE_BASE.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` §9.1 (kb_), §10 (phasing); `05-Projects/01-Products/Edufy/plans/EDUFY-2/20_research/R-08_content-legal.md` (L1/L3); `19_MODULE_MAP.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §2 Ф2 (W10), §4 G3 |
| Зависимости | `EDUFY-SCHOOL` (только W1 `set_`/`org_` + as-is `edu_disciplines` — может стартовать сразу после W1-подмножества, НЕ ждёт W2–W4 полностью) |
| Порядок | 2 (параллельно `EDUFY-AI`/`EDUFY-BILLING`; релиз — Ф2, старт работ рекомендован сразу после `EDUFY-SCHOOL` W1) |
| Routing-заметка | `plan-design` — Fable/high (юр-workflow каталога — новая целина). `plan-exec`: юр-workflow/gate G3-enforcement — Fable/high; наследование-резолвер/CRUD каталога — Sonnet/medium |

### EDUFY-VIDEO — Контент-продакшн и real-time видео-tutor

| Поле | Значение |
|:--|:--|
| PLAN-ID | кодовое имя `EDUFY-VIDEO` (date-based ID — при создании) |
| Title | Edufy v2 — batch-пайплайн видео-курсов (`cnt_`/`vid_`) + real-time tutor (`library_assist`-first) |
| Scope (волны) | W11 (`cnt_`/`vid_`) + real-time tutor (additive, НЕ волна) — дельтой волны EDUFY-2 не затронуты (§0-Р.2 roadmap) |
| Scope (capability) | Batch-пайплайн поверх `kb_entries`+`ai_tasks`, human-QA-гейт, возрастная категория (G5)/AI-маркировка (G6)/журнал генераций (L4); real-time tutor `library_assist`-first; `avatar_stream`/`hybrid` — future-веха за отдельным entitlement, вне scope |
| Кодовые модули (P5) | `ContentStudio` (cnt_/vid_-часть), `Tutoring` (M13 video-режим) |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/14_CONTENT_PIPELINE.md`; `15_REALTIME_TUTOR.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` §9 (W11, §9.2 additive real-time), §10; `05-Projects/01-Products/Edufy/plans/EDUFY-2/20_research/R-06_realtime-video.md` (вердикт `GO-с-деградацией`); `R-07_video-pipeline-costs.md`; `R-08_content-legal.md` (L4/L5/L6/L8); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/12_MONETIZATION.md` §5.8 #10–14, §6.3–6.4 (решения основателя, НЕ вход механики); `19_MODULE_MAP.md`; `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §2 Ф3, §4 (G4/G5/G6), §5.Ф3 |
| Зависимости | `EDUFY-KB` (W10 `kb_entries`); `EDUFY-AI` (W7 `ai_tasks`/`ai_sessions`) |
| Порядок | 5 (самая поздняя точка контент-движка; параллельно `EDUFY-COMMS` после разблокировки) |
| Routing-заметка | `plan-design` — Fable/high (pivotal-feasibility real-time видео). `plan-exec`: лестница деградации/биометрия-гейт G4/human-QA-гейт — Fable/high; batch-джоб/CRUD — Opus/high или Sonnet/medium по риску |

### EDUFY-GOV — Министерский контур: членство чиновника, история подчинения, read-only витрины (новый, WD-3)

| Поле | Значение |
|:--|:--|
| PLAN-ID | кодовое имя `EDUFY-GOV` (date-based ID — при создании) |
| Title | Edufy v2 — надшкольный министерский контур: `idt_ministry_staff`, `org_school_ministry_history`, read-only витрины `gov_*`, изоляция от репетиторского/`mkt_`-контура |
| Scope (волны) | WD-3 (§0-Р.1 roadmap): №1–4 дельты — `idt_ministry_staff`, `org_school_ministry_history`, `gov_ministry_school_stats_daily` (nightly, school-scoped источники), `gov_school_contingent_snapshots` (годовой поток класса ОО-1; построчный маппинг бланка — `[UNVERIFIED]`, закрывается при реализации по официальному бланку Росстата) |
| Scope (capability) | §C (DP-10, вне M-нумерации): роль чиновника read-only буквально (инв. 81 — только `gov.*.view`), изоляция гос-агрегатов от B2C/`mkt_` (инв. 80 + периметр §3.2 delta-schema), no-PII в витринах (инв. 82), история подчинения close+open (инв. 83), школа без министерства невидима контуру (инв. 84); k-anonymity k≥5 для всех `gov_*`-агрегатов (D17); мин-во НЕ участник соц-поверхностей (вердикт 16 §, P4) |
| Кодовые модули (P5) | `Government` (потребляет `Analytics`, `Contingent`) |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` §1 №1–4, §2 (инв. 80–84), §3.2 (периметр изоляции); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-10` (министерский контур); `05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P1-gov-reporting-integrations.md` (RAG-основания: ОО-1/приказ №483); БД-спека P6 (`gov_`-разделы + enforcement инв. 80–84); `19_MODULE_MAP.md` (`Government`); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §0-Р.1 (WD-3) |
| Зависимости | `EDUFY-SCHOOL` (WD-1 `idt_school_enrollments` — источник счётчиков контингента; `Contingent`/`SchoolOrg`); `EDUFY-COMMS` (W9 `Analytics` — `gov_ministry_school_stats_daily` агрегирует состав директорской витрины) |
| Порядок | 6; активация — триггер B2G-пилота (подключение первого министерства), не календарь |
| Routing-заметка | `plan-design` — Fable/high (изоляция контуров — самая дорогая точка утечки, pre-mortem P2/D10; k-анонимность). `plan-exec`: enforcement инв. 80–84 + k≥5 — Fable/high; nightly-джобы витрин/CRUD реестра министерств — Sonnet/medium |

### EDUFY-MARKET — Маркетплейс живых репетиторов «на вырост» (новый, WD-5)

| Поле | Значение |
|:--|:--|
| PLAN-ID | кодовое имя `EDUFY-MARKET` (date-based ID — при создании) |
| Title | Edufy v2 — маркетплейс авторов: профили, листинги, модерация заявок, покупки, live-сессии, леджер автора |
| Scope (волны) | WD-5 (§0-Р.1 roadmap): №14–19 дельты (`mkt_author_profiles`/`mkt_listings`/`mkt_submissions`/`mkt_purchases`/`mkt_live_sessions`/`mkt_author_ledger`) + №24–26 (enum `crs_courses.scope=author_marketplace`, морф `mod_reports→mkt_listings`, consent `marketplace_live_participation`) |
| Scope (capability) | §K (DP-13, вне M-нумерации): цикл «курс→модерация→публикация→продажа» (FSM-03), покупатель — только взрослый (инв. 98), append-only деньги + фиксация `commission_rate` момента сделки (инв. 99), премодерация обязательна (инв. 100), live с несовершеннолетним — запись+consent (инв. 101), снятие листинга не отменяет доступ (инв. 102), платформенный контур без `school_id` (инв. 97 — внутри периметра изоляции инв. 80). **Вне scope:** тарифная сетка комиссий (D9 — решения основателя, `03_FOUNDER_DECISIONS.md`); форумный модуль Chatom (D8) |
| Кодовые модули (P5) | `Marketplace` (потребляет `Tutoring`, `Billing`, `Moderation`, `Files`) |
| Входные артефакты | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/delta-schema-v2.md` §1 №14–19/№24–26, §2 (инв. 97–102); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/domains/DP-13` (маркетплейс); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/processes/FSM-03` (эталон P3); `05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P1-tutor-marketplace.md` (RAG-основания: Stepik/Udemy/Outschool-паттерны); БД-спека P6 (`mkt_`-разделы + enforcement 97–102); `19_MODULE_MAP.md` (`Marketplace`); `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §0-Р.1 (WD-5) |
| Зависимости | `EDUFY-SCHOOL` (`Identity`/consents №26); `EDUFY-BILLING` (reuse `bil_invoices`/`bil_payments`); `EDUFY-AI` (W7 `ai_tasks` — AI-пре-скрин заявок); `EDUFY-COMMS` (`Moderation`: PrescreenGate, морф `mod_reports`); `Files` (записи live-сессий, retention-контур) |
| Порядок | 7 (последний в графе); активация — явный триггер владельца (D9: «идея для исследования» → продуктовое решение о запуске) |
| Routing-заметка | `plan-design` — Fable/high (детская площадка + деньги: safety-минимум, юр-развилки verification/payout — юр-пакет). `plan-exec`: леджер/комиссия/consent-гейт live — Opus/high или Fable/high (финансовая целостность + child-safety); каталог/CRUD листингов — Sonnet/medium |

## 2. Граф зависимостей (ревизия P7.2)

```
EDUFY-SCHOOL (1, немедленно; гейт D13 — §7 п.4)
  ├─→ EDUFY-AI (2) ──→ EDUFY-BILLING (3) ──→ EDUFY-COMMS (4) ← также EDUFY-AI (W7 FK) и EDUFY-SCHOOL (W4)
  ├─→ EDUFY-KB (2, параллельно) ──→ EDUFY-VIDEO (5) ← также EDUFY-AI (W7)
  ├─→ EDUFY-GOV (6, триггер B2G) ← также EDUFY-COMMS (W9 Analytics)
  └─→ EDUFY-MARKET (7, триггер владельца D9) ← также EDUFY-BILLING, EDUFY-AI, EDUFY-COMMS (Moderation)
```

| Потомок | Зависит от | Может стартовать параллельно с |
|:--|:--|:--|
| `EDUFY-SCHOOL` | — | — |
| `EDUFY-KB` | `EDUFY-SCHOOL` (W1-подмножество) | `EDUFY-AI`, `EDUFY-BILLING`, остаток `EDUFY-SCHOOL` (W2–W4, WD-1/WD-2) |
| `EDUFY-AI` | `EDUFY-SCHOOL` (W3+W4 целиком) | `EDUFY-KB` |
| `EDUFY-BILLING` | `EDUFY-AI` | — |
| `EDUFY-COMMS` | `EDUFY-SCHOOL`, `EDUFY-AI`, `EDUFY-BILLING` | `EDUFY-VIDEO` (после разблокировки обоих) |
| `EDUFY-VIDEO` | `EDUFY-KB`, `EDUFY-AI` | `EDUFY-COMMS` |
| `EDUFY-GOV` | `EDUFY-SCHOOL` (WD-1), `EDUFY-COMMS` (W9) + триггер B2G | `EDUFY-VIDEO`, `EDUFY-MARKET` |
| `EDUFY-MARKET` | `EDUFY-SCHOOL`, `EDUFY-BILLING`, `EDUFY-AI`, `EDUFY-COMMS` (Moderation) + триггер владельца (D9) | `EDUFY-GOV`, `EDUFY-VIDEO` |

Граф ацикличен; порядок согласован с `02_DATA_MODEL.md` §6/§10 (волны
W1→W2→W3→W4∥→W5→W6→W7→W8→W9; W10←W1; W11←W10+W7; real-time←W11+W7 —
самовольно не пересобран, ревизия P7.2 только добавила листья WD-3/WD-5) и
критическим путём roadmap §3: **W1(+WD-1)→W2→W3→W7→W8** → **W5→W6→W9** →
**W11→real-time**; срезы WD-2 (внутри `EDUFY-SCHOOL`), WD-3 (`EDUFY-GOV`) и
WD-5 (`EDUFY-MARKET`) — вне критического пути, активируются параллельно/по
триггеру.

## 3. Сегмент 3 (OneRoster-экспорт) — не отдельный потомок

M3 Should «OneRoster Gradebook-экспорт» (сегмент 3, D11) НЕ выделен в отдельный
PLAN-ID: это экспортный слой поверх уже готовой схемы (маппинг `02_DATA_MODEL.md`
§7 зафиксирован), без новой волны/таблицы, активируемый по явному решению
основателя (D11 — «госшколы только интеграцией», Ф3 в roadmap). Реализуется как
follow-up задача внутри ~~`EDUFY-CORE`~~ `EDUFY-SCHOOL` (ревизия P7.2; после его
закрытия, отдельным plan-design-заходом) в момент активации сегмента 3 — не
раньше. Интеграционный экспорт в `gov_`-контур министерства (WD-3) — НЕ то же
самое: это `EDUFY-GOV` (внутриплатформенные витрины), OneRoster — внешний
стандарт-экспорт. Ф4 (Backlog, Could-пул) потомков не получает по той же
причине (активация по триггеру, не заранее).

## 4. Передача

**Статус bootstrap:** потомок №1 `EDUFY-SCHOOL` → `2026.07.12-EDUFY-SCHOOL`
создан 2026-07-12 (plan-design new, Fable/high; дом — репо
`~/projects/edufy/plans/`; 7 фаз, P0/P1 детализированы 8 items, P2–P6 скелеты;
lint OK). Остальные потомки — по мере разблокировки графа §2.

Планы-потомки создаются командой `/task:plan-design new` (Fable/high, per D2)
в порядке §2, начиная с `EDUFY-SCHOOL`. ID каждого потомка — date-based по
plan-protocol 2.0, чеканится при создании; имена реестра — codename. Каждый
план-потомок при создании обязан явно сослаться на этот реестр
(`05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`) и `01_IMPL_ROADMAP.md`
(включая ревизию §0-Р) как источник scope — не переизобретать волны/capability;
обязательства-предусловия §7 — входной чек-лист каждого `plan-design`.

## 5. Перекладка отложенных решений (OQ → потомок)

Маршрутизировано с `05-Projects/01-Products/Edufy/plans/EDUFY-2/open-questions.md` (адресат перекладки — P7);
молчаливая потеря OQ недопустима — каждый OQ назначен конкретному потомку как
входное решение:

| OQ | Суть | Потомок-получатель | Тип решения | Куда входит |
|:--|:--|:--|:--|:--|
| **OQ-2** | COI-guard «учитель = родитель своего ученика» — нужен ли guard вообще (пересечение `idt_class_subjects.teacher_id` × `idt_parent_links` × roster) | `EDUFY-SCHOOL` | **owner decision** (дублируется в `03_FOUNDER_DECISIONS.md` §3 п.4) | вход `plan-design`: реализационный toggle в `Journal`/`Contingent`; схему не меняет |
| **OQ-3** | Приоритет согласия между несколькими законными представителями при спорной опеке (152-ФЗ) — последний пишущий «перекрывает» другого | `EDUFY-SCHOOL` | **юр-пакет** (соответствует J5 `03_FOUNDER_DECISIONS.md` §2) | вход `plan-design`: механика разрешения конфликта согласий в `Identity`/consents (W1); механизм append-only готов на оба исхода |
| **OQ-4** | Возрастной порог самостоятельного управления `idt_consents` + age-gate на DM ученик↔учитель (Remind-паттерн). **Число 13 изъято** (P0.15/F-106, 2026-08-13): федерального возрастного порога в 152-ФЗ нет, порог — юр-вердикт, кандидат **14** (ст. 26 ГК РФ + письмо РКН от 30.03.2023 № 08-26424); seed-дефолт `13` снят из §3.12 БД-спеки ещё `P0.13`, здесь снят последний носитель числа. Живой вопрос — **`OQ-3`** `open-questions.md` (D214) | фаза **P10** (age-gate) + фаза **P2** (порог самосогласия) | **юр-пакет** (соответствует J6 `03_FOUNDER_DECISIONS.md` §2) | вход `plan-design`: age-gate — политики `Messenger` (`BC-9`, `set_`-ключи, не хардкод); порог самосогласия по тому же юр-вердикту enforcement-ится в `Identity` (`BC-1`) — кросс-фазовая заметка обязательна в обоих. **До вердикта значения нет, и гейт закрыт** (fail-closed инв. 28, то же правило, что `birth_date IS NULL`) |

Статусы OQ-2/OQ-3/OQ-4 в `open-questions.md` помечены «переложен → <потомок>»
этим же item'ом (P7.2).

## 6. Carried-forward done-факты: **ничего**

> **Редакция greenfield (2026-08-07, `P0.2` плана `2026.08.06-EDUFY-BUILD`, D1, F-62).**
> Раздел закреплял четыре артефакта `EDUFY-CORE` как «готовое, не переделывать — вход
> `EDUFY-SCHOOL`». Все четыре — производные от легаси, которое сносится (D1), поэтому
> **carried-forward-набор пуст**.

| Бывший артефакт | Почему не переносится |
|:--|:--|
| Ветка `feat/edufy-core` (от `chore/bootstrap-base`) | Ветка существует и на ней ведётся работа, но она больше не «сделанный вход»: её содержимое (185 файлов `app/**`, 57 миграций) сносится фазой P1 |
| Additive-only guard `scripts/check-additive-migrations.sh` + шаг CI `Additive-only migrations guard` (`.github/workflows/tests.yml`, `--baseline origin/main`) | Дисциплина additive-only отменена (F-61). На greenfield-ветке guard **вырождается**: после удаления 57 миграций сравнение с `origin/main` либо валит каждый PR, либо пропускает всё — новые файлы это `Schema::create(...)`, который guard игнорирует по конструкции. Скрипт и шаг CI удаляются вместе с легаси (фаза P1) |
| `00_INVENTORY.md` — 11 as-is-таблиц, freeze-baseline `f81f4281`/`c193064`, 3 расхождения дизайн↔код | Описывает таблицы, которых в репозитории не будет. Помечен `status: superseded` (P0.1, F-62); живёт в архиве `plans/archive/EDUFY-2/root/00_INVENTORY.md [removed from tree 2026-10-10]` как провенанс, нормативной силы не имеет |
| Реестр 56 as-is-таблиц как «неизменяемая опора» | §1 БД-спеки переквалифицирован в нормативную часть целевой схемы, freeze-baseline снят (F-60) |

**Что реально наследуется — не «сделанное», а нормативный вход:** канон
`docs/03_Dev/design/**` + `docs/03_Dev/Database_Schema (Edufy).md` (греенфилд-редакция).
Первые слои реализации (`Modules/<Name>`-скелет, движок `set_`+резолвер, сид-реестр
ключей, тест/фабрика-обвязка) исполняются заново фазой **P1** этого плана, волны —
фазами **P2…P14**. Коммиты — только явными путями, никогда `git add -A`: рабочее дерево
несёт посторонние docs-sync файлы.

## 7. Обязательства-предусловия потомков (сквозной чек-лист `plan-design`)

> **Адресаты переписаны P0.1 плана `2026.08.06-EDUFY-BUILD` (2026-08-07):** восемь
> планов-потомков реестра §1 не создаются (D2) — их обязательства исполняют фазы
> единого плана. Маппинг: `EDUFY-SCHOOL` → фазы **P2–P7** (по предмету обязательства:
> identity — P2, переходы/WD-1 — P6); `EDUFY-COMMS` → **P10**; `EDUFY-GOV` → **P13**;
> `EDUFY-MARKET` → **P13** (`research/00-user-intent.md` §7.3: порядок волн
> identity→расписание→журнал→файлы→переходы→секции→AI→биллинг→comms→KB→video→gov/market
> = фазы P2…P13 ровно в этом порядке; `research/02-inherited-decisions.md` §1 D11).
> Содержание обязательств НЕ пересматривается здесь (содержательная правка — P0.2–P0.14).

1. **D10 — enforcement инвариантов:** каждый инвариант волны 74–102 имеет явную
   enforcement-точку (enforcement-реестр §5 БД-спеки P6); реализационные
   потомки пишут инвариант-тесты **первым слоем W1** своего scope.
2. ~~**D11 — backfill `idt_school_enrollments`**~~ — **обязательство снято**
   (2026-08-07, `P0.2`, D1 греенфилд, F-64): восстанавливать нечего, продакшна и
   данных нет; скрипт обработал бы 0 строк, а маркер `entry_order_ref='backfill:…'`
   и дисклеймер «ретро-история не для гос-сертификации» остались бы нормативными
   навсегда. Backfill-спека удалена из §3.16 БД-спеки. Остаётся в силе то, что
   обязательством не было и не отменяется: **единый сервис зачисления —
   единственный write-путь к обоим зёрнам членства и носитель инв. 91/92** (фаза P6).
3. **D12 — partial unique:** per-таблица вердикты БД-спеки P6 для инвариантов
   «единственности активного» (75/85/92) — `WHERE is_active`/`status IN …`
   вместо чисто сервисной проверки (гонки параллельных INSERT).
4. **D13 — гейт провизорных enum:** реализация не стартует до финализации.
   Факт на момент ревизии: `StudentTransferStatus` финализирован (FSM-02, P3);
   остальные — финализированы P6; **`EducationForm` — значения за юр-пакетом**:
   миграция таблицы допустима (enum additive-расширяем), продакшн-значения не
   хардкодить до юр-вердикта.
5. **D15 — модульный скелет:** module-per-bounded-context (`Modules/<Name>` по
   `19_MODULE_MAP.md`), DDD-слои внутри, enforcement Pest+Deptrac **с P0**
   каждого потомка (ADR `ADR-mega-portal-architecture.md`).
6. **D17 — вердикты владельца по OQ-5:** запрет наследования consents между
   школами (enforcement — `Identity`, **фаза P2 этого плана**, было `EDUFY-SCHOOL`);
   k≥5 для `gov_*`-агрегатов (**фаза P13 этого плана**, было `EDUFY-GOV`); кросс-школьный
   конфликт-warning расписания — вне scope MVP (кандидат Ф4-триггера).
   **Дополнено P0.15/F-108 (2026-08-13) — правило вторичного подавления.** Порога k≥5
   недостаточно: два независимо опубликованных среза, каждый из которых сам по себе
   проходит k≥5, вычитанием один из другого восстанавливают подавленную ячейку
   (differencing attack). Обязательство дополняется двумя правилами: (а) **complementary
   suppression** — при подавлении ячейки по k≥5 подавляется и достаточное число соседних
   ячеек того же среза, чтобы подавленное значение не восстанавливалось из итогов строки
   и столбца; (б) **запрет публикации взаимно-восстановимых срезов** — два среза с
   пересекающимся множеством субъектов и разной разбивкой не публикуются одновременно,
   если разность их итогов даёт группу < k. Enforcement — **фаза P13** (тот же адресат,
   что порог); механизм — DDL-подавление + инвариант с детектор-запросом.
   **Юр-квалификация исправлена (`P0.13`, 2026-08-12):** приказ РКН № 996 **отменён**
   (действует № 140 от 19.06.2025 с 01.09.2025), **k-порога в праве РФ нет** — k≥5 есть
   внутренняя риск-мера платформы, а не исполнение нормы; формулировка «Роскомнадзор
   требует k=5» запрещена как ложное утверждение. Достаточность порога — **`OQ-7`**
   (D210), владелец.
7. **F-1 (P7.1 cross-audit, `[major]`):** переформулировка safety-инвариантов
   25/26/29/30 на D14-носители — обязательство **фазы P10 этого плана** (было
   `EDUFY-COMMS`, W5, первый слой инвариант-тестов), если владелец не выберет точечный
   реопен P6.2/P6.3.
8. **Замороженные контракты SOCKIT** (privacy-scopes/events v1.1, prescreen
   v1.2) — read-only вход **фазы P10/фазы P13 этого плана** (было
   `EDUFY-COMMS`/`EDUFY-MARKET`): дыра → правка контракта на стороне SOCKIT
   (новый D# донора), не самоправка Edufy.

## 7.1 Входной чек-лист волновой фазы (P0.15, 2026-08-13)

> **Почему раздел появился.** Обязательства §7 адресовались «каждому плану-потомку»
> (`plan-design` восьми потомков). D2 слил потомков в один план — адресат «каждого
> потомка» схлопнулся, и F-68 `[Major]` зафиксировал потерю адресата. `P0.1` переписал
> адресатов на фазы поимённо, но обязательства остались **списком**: исполнитель фазы
> `Pn` не мог за один взгляд узнать, какие из восьми применимы к нему. Настоящий раздел —
> проекция §7 на фазы: **входной чек-лист**, требуемый `Scope Included` п. 5 `P0.15`.
>
> **Как пользоваться.** Перед стартом фазы `Pn` прогоняется её колонка: каждый ✅-пункт
> обязан быть выполнимым на входе (артефакт существует, вердикт вынесен), иначе фаза
> **не стартует** — это эскалация, а не «уточнится по ходу». Пустая клетка = обязательство
> к фазе не применяется, и это заявленный факт, а не пропуск.

| Обязательство §7 | P1 | P2 | P3 | P4 | P5 | P6 | P7 | P8 | P9 | P10 | P11 | P12 | P13 | P14 |
|:--|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|
| **1. D10** — инвариант-тесты первым слоем, механизм каждого номера — из enforcement-реестра §5 БД-спеки | | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| **2. D11** — backfill `idt_school_enrollments` | — снято (D1/F-64: восстанавливать нечего) — | | | | | | | | | | | | | |
| **2′.** Единый сервис зачисления — единственный write-путь к обоим зёрнам и носитель инв. 91/92 | | ✅ | | | | ✅ | | | | | | | | |
| **3. D12** — partial unique вместо сервисной проверки для «единственности активного» (75/85/92) | | ✅ | | | | ✅ | ✅ | | | | | | ✅ | |
| **4. D13** — гейт провизорных enum: реализация не стартует до финализации; `EducationForm` — значения за юр-вердиктом | | ✅ | ✅ | ✅ | | ✅ | ✅ | | | | | | ✅ | |
| **5. D15** — module-per-bounded-context + DDD-слои + enforcement Pest/Deptrac | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| **6. D17** — запрет наследования consents между школами | | ✅ | | | | | | | | | | | | |
| **6′. D17** — k≥5 + **вторичное подавление** и запрет взаимно-восстановимых срезов | | | | | | | | | | | | | ✅ | |
| **7. F-1** — safety-инварианты 25/26/29/30 на D14-носители, первым слоем инвариант-тестов | | | | | | | | | | ✅ | | | | |
| **8.** Замороженные контракты SOCKIT read-only; дыра → D# донора, не самоправка | | | | | | | | | | ✅ | | | ✅ | |

**Девятое обязательство, введённое пересборкой roadmap** (`01_IMPL_ROADMAP.md` §0-Р2.4 (а),
гейт **G9**): фаза, создающая партиционированный носитель либо витрину, не считается
закрытой без партиционного ключа, ключа retention в реестре `set_`, работающего
detach-drop и индексов под СОБСТВЕННЫЕ горячие запросы. Применимо к **P1** (`audit_log`),
**P3**/**P4** (индексы журнала), **P5** (`notifications`, partial index дайджеста,
retention-джоб), **P8** (`ai_task_payloads`), **P9** (цепочка ledger), **P10** (витрины
W9), **P13** (гос-витрины). Операционная часть (нагрузочный прогон 10×) — **релизный гейт
G9**, не item плана: причина и адресат — §0-Р2.4 (б).
